package main

import (
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"testing"
)

func TestGameDepotNativeStartupPreservesInstancePathsAndArguments(t *testing.T) {
	const serverName = `Ada's "Game" $Name`
	const worldName = "Private World"
	const configuredPassword = `example'$password! "game"`
	const arkServerName = `Ada's "Game" ?Port=7777 #Private`
	const arkPassword = "Test.ARK-Password_42"
	const logTimestamp = "2026-12-03__12-34-56"
	testBin := t.TempDir()
	if err := os.WriteFile(filepath.Join(testBin, "date"), []byte("#!/bin/sh\nprintf '%s\\n' '"+logTimestamp+"'\n"), 0o750); err != nil {
		t.Fatal(err)
	}
	tests := []struct {
		name       string
		binary     string
		command    string
		appID      string
		libraryDir string
		direct     bool
		variables  map[string]string
		arguments  []string
	}{
		{
			name:       "Valheim",
			binary:     "valheim_server.x86_64",
			command:    `SteamAppId=892970 LD_LIBRARY_PATH=./.steam/sdk64:./linux64:./docker exec {{arg:INSTANCE_DIR}}/valheim_server.x86_64 -name {{arg:SERVER_NAME}} -port {{PORT_GAME}} -world {{arg:WORLD_NAME}} -password {{depot-password:SERVER_PASSWORD}} -nographics -batchmode -savedir {{arg:INSTANCE_DIR}}/.config/unity3d/IronGate/Valheim`,
			appID:      "892970",
			libraryDir: "./.steam/sdk64:./linux64:./docker",
			direct:     true,
			arguments: []string{
				"-name", serverName, "-port", "28000", "-world", worldName, "-password", configuredPassword,
				"-nographics", "-batchmode", "-savedir", "{{INSTANCE_DIR}}/.config/unity3d/IronGate/Valheim",
			},
		},
		{
			name:    "ARK Survival Evolved",
			binary:  "ShooterGame/Binaries/Linux/ShooterGameServer",
			command: `cd -- {{arg:INSTANCE_DIR}}/ShooterGame/Binaries/Linux && exec ./ShooterGameServer 'TheIsland?SessionName='{{ark-session:SERVER_NAME}}'?Port={{PORT_GAME}}?QueryPort={{PORT_QUERY}}?RCONEnabled=True?RCONPort={{PORT_RCON}}?MaxPlayers=24?listen?ServerAdminPassword='{{depot-password:ARK_ADMIN_PASSWORD}} -log`,
			variables: map[string]string{
				"ADMIN_PASSWORD": arkPassword,
				"SERVER_NAME":    arkServerName,
				"PORT_QUERY":     "28002",
				"PORT_RCON":      "28001",
			},
			arguments: []string{
				`TheIsland?SessionName=Ada's "Game"  Port 7777  Private?Port=28000?QueryPort=28002?RCONEnabled=True?RCONPort=28001?MaxPlayers=24?listen?ServerAdminPassword=` + arkPassword,
				"-log",
			},
		},
		{
			name:       "7 Days to Die",
			binary:     "7DaysToDieServer.x86_64",
			command:    `LD_LIBRARY_PATH=. exec {{arg:INSTANCE_DIR}}/7DaysToDieServer.x86_64 -logfile "./output_log__$(date +%Y-%m-%d__%H-%M-%S).txt" -configfile=serverconfig.xml -quit -batchmode -nographics -dedicated -UserDataFolder={{arg:INSTANCE_DIR}}/.local/share/7DaysToDie`,
			libraryDir: ".",
			direct:     true,
			arguments: []string{
				"-logfile", "./output_log__" + logTimestamp + ".txt",
				"-configfile=serverconfig.xml", "-quit", "-batchmode", "-nographics", "-dedicated", "-UserDataFolder={{INSTANCE_DIR}}/.local/share/7DaysToDie",
			},
		},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			instanceDir := filepath.Join(t.TempDir(), "Customer's Game Server")
			binary := filepath.Join(instanceDir, tt.binary)
			if err := os.MkdirAll(filepath.Dir(binary), 0o750); err != nil {
				t.Fatal(err)
			}
			capture := "#!/bin/sh\nprintf '%s\\n' \"$PWD\" \"${SteamAppId-}\" \"${LD_LIBRARY_PATH-}\" \"$@\"\n"
			if err := os.WriteFile(binary, []byte(capture), 0o750); err != nil {
				t.Fatal(err)
			}
			values := map[string]string{
				"INSTANCE_DIR":    instanceDir,
				"ADMIN_PASSWORD":  configuredPassword,
				"SERVER_PASSWORD": configuredPassword,
				"SERVER_NAME":     serverName,
				"WORLD_NAME":      worldName,
				"PORT_GAME":       "28000",
				"PORT_QUERY":      "28001",
			}
			for key, value := range tt.variables {
				values[key] = value
			}
			rendered, err := renderGameserverCommand(tt.command, values)
			if err != nil {
				t.Fatal(err)
			}
			expectedBinary, mode, required, err := resolveExpectedStartExecutable(instanceDir, rendered, "")
			if err != nil || required != tt.direct || (tt.direct && (mode != "direct_binary" || expectedBinary != binary)) {
				t.Fatalf("unexpected start validation: path=%q mode=%s required=%t err=%v", expectedBinary, mode, required, err)
			}
			if tt.direct {
				exists, executable, err := validateSniperStartExecutablePath(instanceDir, expectedBinary, nil)
				if err != nil || !exists || !executable {
					t.Fatalf("start executable %q: exists=%t executable=%t err=%v", expectedBinary, exists, executable, err)
				}
			}
			if err := validateBinaryExists(instanceDir, rendered); err != nil {
				t.Fatal(err)
			}
			if _, err := writeStartScript(instanceDir, rendered); err != nil {
				t.Fatal(err)
			}
			cmd := exec.Command("/bin/bash", filepath.Join(instanceDir, "_easywi", "start.sh"))
			cmd.Env = append(os.Environ(), "SteamAppId=", "LD_LIBRARY_PATH=", "PATH="+testBin+":"+os.Getenv("PATH"))
			output, err := cmd.CombinedOutput()
			if err != nil {
				t.Fatalf("run generated start script: %v: %s", err, output)
			}
			expected := []string{filepath.Dir(binary), tt.appID, tt.libraryDir}
			for _, arg := range tt.arguments {
				expected = append(expected, strings.ReplaceAll(arg, "{{INSTANCE_DIR}}", instanceDir))
			}
			if actual := strings.Split(strings.TrimSuffix(string(output), "\n"), "\n"); !slices.Equal(actual, expected) {
				t.Fatalf("start script produced %q, want %q", actual, expected)
			}
		})
	}
}

func TestStartValidationFindsMissingBinaryAfterEnvironmentAndExec(t *testing.T) {
	instanceDir := t.TempDir()
	path, mode, required, err := resolveExpectedStartExecutable(instanceDir, `LD_LIBRARY_PATH="./private libs:./lib" exec -- ./missing.x86_64 -batchmode`, "")
	if err != nil || path != filepath.Join(instanceDir, "missing.x86_64") || mode != "direct_binary" || !required {
		t.Fatalf("expected binary after the environment and exec, got path=%q mode=%s required=%t err=%v", path, mode, required, err)
	}
	exists, executable, err := validateSniperStartExecutablePath(instanceDir, path, nil)
	if err != nil || exists || executable {
		t.Fatalf("expected missing executable %q, got exists=%t executable=%t err=%v", path, exists, executable, err)
	}
}

func TestGameDepotProjectZomboidKeepsTheNativeExitStatus(t *testing.T) {
	const command = `cd -- {{arg:INSTANCE_DIR}} || exit
if ! ./jre64/bin/java -version >/dev/null 2>&1; then
    printf '%s\n' 'The bundled Project Zomboid Java could not start.' >&2
    exit 1
fi
export PATH="$PWD/jre64/bin:$PATH"
export LD_LIBRARY_PATH="./linux64:.:./jre64/lib:./jre64/lib/amd64${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
if [ -f ./jre64/lib/libjsig.so ]; then
    export LD_PRELOAD="${LD_PRELOAD:+$LD_PRELOAD:}./jre64/lib/libjsig.so"
fi
exec ./ProjectZomboid64 -servername server -adminpassword {{depot-password:ADMIN_PASSWORD}} -port {{PORT_GAME}} -udpport {{PORT_QUERY}} -cachedir={{arg:INSTANCE_DIR}}/Zomboid`
	const password = `example'$password! "game"`
	instanceDir := filepath.Join(t.TempDir(), "Customer's Game Server")
	for path, contents := range map[string]string{
		"jre64/bin/java":   "#!/bin/sh\ntest \"$1\" = '-version'\n",
		"ProjectZomboid64": "#!/bin/sh\nprintf '%s\\n' \"$$\" \"$PWD\" \"$LD_LIBRARY_PATH\" \"$@\"\nexit 17\n",
	} {
		writeCS2BuildFixture(t, instanceDir, path, contents)
		if err := os.Chmod(filepath.Join(instanceDir, path), 0o750); err != nil {
			t.Fatal(err)
		}
	}
	rendered, err := renderGameserverCommand(command, map[string]string{
		"INSTANCE_DIR": instanceDir, "ADMIN_PASSWORD": password, "PORT_GAME": "28000", "PORT_QUERY": "28001",
	})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := writeStartScript(instanceDir, rendered); err != nil {
		t.Fatal(err)
	}
	cmd := exec.CommandContext(t.Context(), "/bin/bash", filepath.Join(instanceDir, "_easywi", "start.sh"))
	cmd.Env = append(os.Environ(), "LD_LIBRARY_PATH=", "LD_PRELOAD=")
	output, err := cmd.CombinedOutput()
	var status *exec.ExitError
	if !errors.As(err, &status) || status.ExitCode() != 17 {
		t.Fatalf("expected the native exit status, got %v: %s", err, output)
	}
	expected := []string{
		strconv.Itoa(cmd.Process.Pid), instanceDir, "./linux64:.:./jre64/lib:./jre64/lib/amd64",
		"-servername", "server", "-adminpassword", password, "-port", "28000", "-udpport", "28001", "-cachedir=" + filepath.Join(instanceDir, "Zomboid"),
	}
	if actual := strings.Split(strings.TrimSpace(string(output)), "\n"); !slices.Equal(actual, expected) {
		t.Fatalf("expected the native process with the reserved ports and one save path: got %q, want %q", actual, expected)
	}
}

func TestGameDepotSatisfactoryStartupExecsNativeBinary(t *testing.T) {
	const command = `exec /bin/sh -c 'handler="${1%/*}/crashpad_handler"; if [ -f "$handler" ] && [ ! -L "$handler" ] && [ ! -x "$handler" ]; then chmod u+x -- "$handler"; fi; exec "$@"' sh {{arg:INSTANCE_DIR}}/Engine/Binaries/Linux/FactoryServer-Linux-Shipping FactoryGame -log -unattended -Port={{PORT_GAME}} -ReliablePort={{PORT_QUERY}}`
	for _, file := range []string{"absent", "regular", "symlink"} {
		t.Run(file, func(t *testing.T) {
			instanceDir := filepath.Join(t.TempDir(), "Customer's Game Server")
			writeCS2BuildFixture(t, instanceDir, satisfactoryLinuxExecutable, "#!/bin/sh\nprintf '%s\\n' \"$$\" \"$PWD\" \"$@\"\n")
			binary := filepath.Join(instanceDir, satisfactoryLinuxExecutable)
			if err := os.Chmod(binary, 0o750); err != nil {
				t.Fatal(err)
			}
			handler := filepath.Join(filepath.Dir(binary), "crashpad_handler")
			target := handler
			if file == "symlink" {
				target = filepath.Join(t.TempDir(), "untouched")
			}
			if file != "absent" {
				if err := os.WriteFile(target, []byte("publisher crash handler"), 0o600); err != nil {
					t.Fatal(err)
				}
			}
			if file == "symlink" {
				if err := os.Symlink(target, handler); err != nil {
					t.Fatal(err)
				}
			}

			rendered, err := renderGameserverCommand(command, map[string]string{
				"INSTANCE_DIR": instanceDir,
				"PORT_GAME":    "28000",
				"PORT_QUERY":   "28001",
			})
			if err != nil {
				t.Fatal(err)
			}
			if err := validateBinaryExists(instanceDir, rendered); err != nil {
				t.Fatal(err)
			}
			if _, err := writeStartScript(instanceDir, rendered); err != nil {
				t.Fatal(err)
			}
			cmd := exec.CommandContext(t.Context(), "/bin/bash", filepath.Join(instanceDir, "_easywi", "start.sh"))
			output, err := cmd.CombinedOutput()
			if err != nil {
				t.Fatalf("run generated start script: %v: %s", err, output)
			}
			expected := []string{strconv.Itoa(cmd.Process.Pid), instanceDir, "FactoryGame", "-log", "-unattended", "-Port=28000", "-ReliablePort=28001"}
			if actual := strings.Split(strings.TrimSpace(string(output)), "\n"); !slices.Equal(actual, expected) {
				t.Fatalf("the service child must exec the engine in place: got %q, want %q", actual, expected)
			}
			if file == "absent" {
				return
			}
			mode := os.FileMode(0o700)
			if file == "symlink" {
				mode = 0o600
			}
			info, err := os.Stat(target)
			if err != nil || info.Mode().Perm() != mode {
				t.Fatalf("unexpected crashpad target permissions: %v, %v", info, err)
			}
		})
	}
}

func TestGameDepotNativeStartupCreatesStablePrivateDefaultsOnlyWhenLaunchingScript(t *testing.T) {
	const command = `{{INSTANCE_DIR}}/start-server.sh -adminpassword {{depot-password:ADMIN_PASSWORD}}`
	newInstance := func(parent, configuredPassword string) string {
		t.Helper()
		dir := filepath.Join(parent, "Customer's Game Server")
		values := map[string]string{"INSTANCE_DIR": dir}
		if configuredPassword != "" {
			values["ADMIN_PASSWORD"] = configuredPassword
		}
		rendered, err := renderGameserverCommand(command, values)
		if err != nil {
			t.Fatal(err)
		}
		if _, err := os.Stat(dir); !os.IsNotExist(err) {
			t.Fatalf("rendering before depot install should leave the instance directory empty: %v", err)
		}
		if err := os.Mkdir(dir, 0o750); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(dir, "start-server.sh"), []byte("#!/bin/sh\nprintf '%s\\n' \"$2\"\n"), 0o750); err != nil {
			t.Fatal(err)
		}
		credentialPath := filepath.Join(dir, ".easywi-credentials", "zomboid-admin-password")
		start := func(params string, firstStart bool) string {
			t.Helper()
			if _, err := writeStartScript(dir, params); err != nil {
				t.Fatal(err)
			}
			if firstStart {
				if _, err := os.Stat(credentialPath); !os.IsNotExist(err) {
					t.Fatalf("writing the start script should not create credentials: %v", err)
				}
			}
			output, err := exec.Command("/bin/bash", filepath.Join(dir, "_easywi", "start.sh")).Output()
			if err != nil {
				t.Fatalf("run generated start script: %v", err)
			}
			return strings.TrimSpace(string(output))
		}
		password := start(rendered, true)
		if len(password) < 16 || password == configuredPassword || strings.Contains(password, "{{") {
			t.Fatal("expected a generated local password")
		}
		info, err := os.Stat(credentialPath)
		if err != nil {
			t.Fatal(err)
		}
		if info.Mode().Perm() != 0o600 {
			t.Fatal("generated credentials must be readable by the instance owner only")
		}
		restart, err := renderGameserverCommand(command, values)
		if err != nil {
			t.Fatal(err)
		}
		if start(restart, false) != password {
			t.Fatal("rebuilding the start script replaced the generated password")
		}
		return password
	}

	passwords := make(map[string]bool)
	for _, unset := range []string{"", "change-me", "{{secret:ADMIN_PASSWORD}}"} {
		password := newInstance(t.TempDir(), unset)
		if passwords[password] {
			t.Fatal("different instances received the same generated credentials")
		}
		passwords[password] = true
	}
}
