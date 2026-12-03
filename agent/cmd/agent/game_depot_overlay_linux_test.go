//go:build linux

package main

import (
	"encoding/xml"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestCS2CachedUpdateMergesInstanceDataIntoNewValveBuild(t *testing.T) {
	previous := t.TempDir()
	live := t.TempDir()
	staged := t.TempDir()
	const stockGameInfo = "GameInfo\n{\n Filesystem\n {\n SearchPaths\n {\n Game csgo\n }\n }\n}\n"

	for _, dir := range []string{previous, live} {
		writeCS2BuildFixture(t, dir, "game/bin/linuxsteamrt64/cs2", "old executable")
		writeCS2BuildFixture(t, dir, "game/csgo/pak01_retired.vpk", "retired content")
		writeCS2BuildFixture(t, dir, "game/csgo/cfg/server.cfg", "old config")
	}
	writeCS2BuildFixture(t, live, "game/csgo/cfg/server.cfg", "hostname customer")
	writeCS2BuildFixture(t, live, "game/csgo/gameinfo.gi", "old gameinfo")
	writeCS2BuildFixture(t, live, "game/csgo/addons/metamod/bin/plugin.so", "existing addon")
	writeCS2BuildFixture(t, live, "game/csgo/maps/customer.vpk", "customer map")
	writeCS2BuildFixture(t, live, "game/csgo/addons/counterstrikesharp/configs/admins.json", "custom access")
	writeCS2BuildFixture(t, live, ".steam-dumps/dump.log", "old installer log")
	writeCS2BuildFixture(t, staged, "game/bin/linuxsteamrt64/cs2", "new executable")
	writeCS2BuildFixture(t, staged, "game/csgo/cfg/server.cfg", "new default config")
	writeCS2BuildFixture(t, staged, "game/csgo/gameinfo.gi", stockGameInfo)
	linkName := "game/csgo/maps/alias.vpk"
	if err := os.Symlink("customer.vpk", filepath.Join(live, linkName)); err != nil {
		t.Fatal(err)
	}

	if err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), gameDepotUpdateProfile{GameDirectory: "game/csgo", CS2: true}); err != nil {
		t.Fatal(err)
	}
	for name, content := range map[string]string{
		"game/bin/linuxsteamrt64/cs2":                             "new executable",
		"game/csgo/cfg/server.cfg":                                "hostname customer",
		"game/csgo/addons/metamod/bin/plugin.so":                  "existing addon",
		"game/csgo/maps/customer.vpk":                             "customer map",
		"game/csgo/addons/counterstrikesharp/configs/admins.json": "custom access",
	} {
		data, err := os.ReadFile(filepath.Join(staged, name))
		if err != nil || string(data) != content {
			t.Fatalf("%s: got %q with error %v, want %q", name, data, err, content)
		}
	}
	gameinfoPath := "game/csgo/gameinfo.gi"
	if contents, err := os.ReadFile(filepath.Join(staged, gameinfoPath)); err != nil || !strings.Contains(string(contents), metamodSearchPath) || strings.Contains(string(contents), "old gameinfo") {
		t.Fatalf("new gameinfo wasn't patched: %q, %v", contents, err)
	}
	retired := "game/csgo/pak01_retired.vpk"
	for _, path := range []string{retired, ".steam-dumps"} {
		if _, err := os.Lstat(filepath.Join(staged, path)); !os.IsNotExist(err) {
			t.Fatalf("unexpected staged path %q: %v", path, err)
		}
	}
	if target, err := os.Readlink(filepath.Join(staged, linkName)); err != nil || target != "customer.vpk" {
		t.Fatalf("customer map link wasn't preserved: %q, %v", target, err)
	}
	name := "game/csgo/cfg/server.cfg"
	stagedInfo, err := os.Stat(filepath.Join(staged, name))
	if err != nil {
		t.Fatal(err)
	}
	liveInfo, err := os.Stat(filepath.Join(live, name))
	if err != nil {
		t.Fatal(err)
	}
	if os.SameFile(stagedInfo, liveInfo) || stagedInfo.Mode().Perm() != liveInfo.Mode().Perm() {
		t.Fatal("staged config must be a distinct file with the same permissions")
	}
	if contents, err := os.ReadFile(filepath.Join(live, gameinfoPath)); err != nil || string(contents) != "old gameinfo" {
		t.Fatalf("live gameinfo was changed: %q, %v", contents, err)
	}
}

func TestCS2CachedUpdateRejectsSymlinksOutsideInstance(t *testing.T) {
	previous := t.TempDir()
	live := t.TempDir()
	staged := t.TempDir()
	target := filepath.Join(t.TempDir(), "target.cfg")
	if err := os.WriteFile(target, []byte("isolated data"), 0600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(target, filepath.Join(live, "external.cfg")); err != nil {
		t.Fatal(err)
	}
	err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), gameDepotUpdateProfile{GameDirectory: "game/csgo", CS2: true})
	if err == nil || !strings.Contains(err.Error(), "symbolic link leaves") {
		t.Fatalf("expected escaping symlink rejection, got %v", err)
	}
	if _, err := os.Lstat(filepath.Join(staged, "external.cfg")); !os.IsNotExist(err) {
		t.Fatalf("escaping symlink was staged: %v", err)
	}
	if data, err := os.ReadFile(target); err != nil || string(data) != "isolated data" {
		t.Fatalf("target path changed: %q, %v", data, err)
	}
}

func TestCS2CachedUpdateRejectsInPlaceMergeAndForeignFiles(t *testing.T) {
	previous := t.TempDir()
	live := t.TempDir()
	staged := t.TempDir()
	const path = "server.cfg"
	writeCS2BuildFixture(t, live, path, "custom")

	profile := gameDepotUpdateProfile{GameDirectory: "game/csgo", CS2: true}
	if err := mergeGameDepotOverlay(live, previous, live, os.Geteuid(), os.Getegid(), profile); err == nil || !strings.Contains(err.Error(), "overlap") {
		t.Fatalf("expected in-place staging rejection, got %v", err)
	}
	if err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid()+1, os.Getegid(), profile); err == nil || !strings.Contains(err.Error(), "unexpected file owner") {
		t.Fatalf("expected foreign file rejection, got %v", err)
	}
	if _, err := os.Lstat(filepath.Join(staged, path)); !os.IsNotExist(err) {
		t.Fatalf("foreign file was staged: %v", err)
	}
	if data, err := os.ReadFile(filepath.Join(live, path)); err != nil || string(data) != "custom" {
		t.Fatalf("live file changed: %q, %v", data, err)
	}
}

func TestSource1CachedUpdatePreservesCustomizationsAndRefreshesStockFiles(t *testing.T) {
	previous := t.TempDir()
	live := t.TempDir()
	staged := t.TempDir()
	for name, content := range map[string]string{
		"srcds_run":                        "old startup",
		"left4dead2/cfg/server.cfg":        "hostname stock",
		"left4dead2/cfg/obsolete.cfg":      "old cfg default",
		"left4dead2/addons/vanilla.vpk":    "old native addon",
		"left4dead2/maps/c1m1_hotel.bsp":   "old native map",
		"left4dead2/maps/customized.bsp":   "original map",
		"left4dead2_dlc2/pak01_dir.vpk":    "the old DLC",
		"steamapps/appmanifest_222860.acf": "old manifest",
	} {
		writeCS2BuildFixture(t, previous, name, content)
		writeCS2BuildFixture(t, live, name, content)
	}
	for name, content := range map[string]string{
		"left4dead2/cfg/server.cfg":                 "hostname local",
		"left4dead2/maps/customized.bsp":            "modified map",
		"left4dead2/maps/community.bsp":             "custom map",
		"left4dead2/addons/sourcemod/configs/a.cfg": "private plugin config",
		"left4dead2/logs/server.log":                "private logs",
		"steamapps/workshop/content/550/12/addon":   "private workshop item",
	} {
		writeCS2BuildFixture(t, live, name, content)
	}
	for name, content := range map[string]string{
		"srcds_run":                        "new startup",
		"left4dead2/cfg/server.cfg":        "hostname new",
		"left4dead2/maps/c1m1_hotel.bsp":   "new native map",
		"left4dead2/maps/customized.bsp":   "new upstream map",
		"left4dead2_dlc2/pak01_dir.vpk":    "the new DLC",
		"steamapps/appmanifest_222860.acf": "new manifest",
	} {
		writeCS2BuildFixture(t, staged, name, content)
	}
	for _, root := range []string{previous, live} {
		if err := os.Symlink("c1m1_hotel.bsp", filepath.Join(root, "left4dead2/maps/obsolete-link.bsp")); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.Symlink("community.bsp", filepath.Join(live, "left4dead2/maps/community-link.bsp")); err != nil {
		t.Fatal(err)
	}

	profile := gameDepotUpdateProfile{GameDirectory: "left4dead2"}
	if err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), profile); err != nil {
		t.Fatal(err)
	}
	for name, content := range map[string]string{
		"srcds_run":                                 "new startup",
		"left4dead2/cfg/server.cfg":                 "hostname local",
		"left4dead2/maps/c1m1_hotel.bsp":            "new native map",
		"left4dead2/maps/customized.bsp":            "modified map",
		"left4dead2/maps/community.bsp":             "custom map",
		"left4dead2/addons/sourcemod/configs/a.cfg": "private plugin config",
		"left4dead2/logs/server.log":                "private logs",
		"left4dead2_dlc2/pak01_dir.vpk":             "the new DLC",
		"steamapps/appmanifest_222860.acf":          "new manifest",
		"steamapps/workshop/content/550/12/addon":   "private workshop item",
	} {
		data, err := os.ReadFile(filepath.Join(staged, name))
		if err != nil || string(data) != content {
			t.Fatalf("%s: got %q with error %v, want %q", name, data, err, content)
		}
	}
	for _, name := range []string{"left4dead2/cfg/obsolete.cfg", "left4dead2/addons/vanilla.vpk", "left4dead2/maps/obsolete-link.bsp"} {
		if _, err := os.Lstat(filepath.Join(staged, name)); !os.IsNotExist(err) {
			t.Fatalf("retired stock file %q survived: %v", name, err)
		}
	}
	if target, err := os.Readlink(filepath.Join(staged, "left4dead2/maps/community-link.bsp")); err != nil || target != "community.bsp" {
		t.Fatalf("unexpected community map link %q: %v", target, err)
	}
}

func TestSource1CachedUpdatePreservesGameSpecificSettings(t *testing.T) {
	for _, scenario := range []struct {
		game    string
		private []string
	}{
		{game: "csgo", private: []string{"steam_appid.txt", "csgo/steam.inf", "csgo/gameinfo.txt"}},
		{game: "garrysmod", private: []string{
			"garrysmod/data/customer.txt",
			"garrysmod/lua/autorun/server/custom.lua",
			"garrysmod/gamemodes/custom/gamemode/init.lua",
		}},
	} {
		t.Run(scenario.game, func(t *testing.T) {
			previous := t.TempDir()
			live := t.TempDir()
			staged := t.TempDir()
			for _, name := range scenario.private {
				writeCS2BuildFixture(t, previous, name, "old default")
				writeCS2BuildFixture(t, live, name, "client data")
				writeCS2BuildFixture(t, staged, name, "new default")
			}
			if err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), gameDepotUpdateProfile{GameDirectory: scenario.game}); err != nil {
				t.Fatal(err)
			}
			for _, name := range scenario.private {
				data, err := os.ReadFile(filepath.Join(staged, name))
				if err != nil || string(data) != "client data" {
					t.Fatalf("%s: got %q with error %v, want client data", name, data, err)
				}
			}
		})
	}
}

func TestPalworldCachedUpdateRegeneratesOnlyItsStockSteamClientCopy(t *testing.T) {
	for _, source := range []string{palworldSteamClient, palworldSteamClientFallback} {
		t.Run(source, func(t *testing.T) {
			previous, live, staged := t.TempDir(), t.TempDir(), t.TempDir()
			for _, tree := range []string{previous, live} {
				writeCS2BuildFixture(t, tree, source, "old verified Steam runtime")
			}
			writeCS2BuildFixture(t, live, palworldGeneratedSteamClient, "old verified Steam runtime")
			writeCS2BuildFixture(t, live, "Pal/Saved/SaveGames/World/Level.sav", "world state")
			writeCS2BuildFixture(t, live, "Pal/Content/Paks/Mods/Customer.pak", "customer mod")
			writeCS2BuildFixture(t, staged, palworldSteamClient, "new verified Steam runtime")
			if err := os.MkdirAll(filepath.Join(staged, "Pal/Binaries/Linux"), 0o700); err != nil {
				t.Fatal(err)
			}
			profile, _ := gameDepotProfile("2394010")
			uid, gid := os.Geteuid(), os.Getegid()
			if err := verifyUnmodifiedGameDepotRuntime(live, previous, uid, gid, profile); err != nil {
				t.Fatal(err)
			}
			if err := mergeGameDepotOverlay(live, previous, staged, uid, gid, profile); err != nil {
				t.Fatal(err)
			}
			if _, err := os.Lstat(filepath.Join(staged, palworldGeneratedSteamClient)); !os.IsNotExist(err) {
				t.Fatalf("old generated Steam library survived the build exchange: %v", err)
			}
			for name, want := range map[string]string{
				palworldSteamClient:                   "new verified Steam runtime",
				"Pal/Saved/SaveGames/World/Level.sav": "world state",
				"Pal/Content/Paks/Mods/Customer.pak":  "customer mod",
			} {
				data, err := os.ReadFile(filepath.Join(staged, name))
				if err != nil || string(data) != want {
					t.Fatalf("%s: got %q with error %v, want %q", name, data, err, want)
				}
			}
		})
	}
}

func TestPalworldCachedUpdateStopsForCustomSteamClientReplacement(t *testing.T) {
	previous, live, staged := t.TempDir(), t.TempDir(), t.TempDir()
	for _, tree := range []string{previous, live} {
		writeCS2BuildFixture(t, tree, palworldSteamClient, "original")
	}
	writeCS2BuildFixture(t, live, palworldGeneratedSteamClient, "modified")
	writeCS2BuildFixture(t, staged, palworldSteamClient, "new build")
	profile, _ := gameDepotProfile("2394010")
	uid, gid := os.Geteuid(), os.Getegid()
	if err := verifyUnmodifiedGameDepotRuntime(live, previous, uid, gid, profile); !errors.Is(err, errGameDepotRuntimeModified) {
		t.Fatalf("expected preflight to refuse a custom library, got %v", err)
	}
	if err := mergeGameDepotOverlay(live, previous, staged, uid, gid, profile); !errors.Is(err, errGameDepotRuntimeModified) {
		t.Fatalf("expected merge to refuse a custom library, got %v", err)
	}
	if data, err := os.ReadFile(filepath.Join(live, palworldGeneratedSteamClient)); err != nil || string(data) != "modified" {
		t.Fatalf("the live library was changed: %q, %v", data, err)
	}
}

func TestNativeCachedUpdatePreservesPrivateState(t *testing.T) {
	tests := []struct {
		appID      string
		configs    []string
		save       string
		stock      string
		additional []string
		credential string
	}{
		{
			appID:   "258550",
			configs: []string{"server/production/cfg/server.cfg"},
			save:    "server/production/proceduralmap.4250.1.sav",
			stock:   "RustDedicated_Data/Config/Default.ini",
			additional: []string{
				"oxide/plugins/CustomPlugin.cs",
				"server/production/player.tokens.db-wal",
				"RustDedicated_Data/Managed/PrivateExtension.dll",
			},
		},
		{
			appID:   "2394010",
			configs: []string{"Pal/Saved/Config/LinuxServer/PalWorldSettings.ini"},
			save:    "Pal/Saved/SaveGames/0/World/Level.sav",
			stock:   "DefaultPalWorldSettings.ini",
		},
		{
			appID:   "1690800",
			configs: []string{"FactoryGame/Saved/Config/LinuxServer/Engine.ini"},
			save:    ".config/Epic/FactoryGame/Saved/SaveGames/server/Campaign.sav",
			stock:   "FactoryGame/Config/DefaultEngine.ini",
			additional: []string{
				".config/Epic/FactoryGame/Saved/SaveGames/ServerSettings.7777.sav",
				".config/Epic/FactoryGame/Saved/SaveGames/blueprints/Campaign/Production.sbp",
				"FactoryGame/Mods/CustomMod/Content.pak",
			},
		},
		{
			appID: "896660",
			configs: []string{
				".config/unity3d/IronGate/Valheim/permittedlist.txt",
				"start_server.sh",
				"BepInEx/config/BepInEx.cfg",
			},
			save:  ".config/unity3d/IronGate/Valheim/worlds_local/Dedicated.db",
			stock: "valheim_server_Data/Resources/unity_builtin_extra",
			additional: []string{
				".config/unity3d/IronGate/Valheim/adminlist.txt",
				".config/unity3d/IronGate/Valheim/bannedlist.txt",
				".config/unity3d/IronGate/Valheim/worlds_local/Dedicated.fwl",
				".config/unity3d/IronGate/Valheim/worlds/Dedicated.db.old",
			},
		},
		{
			appID: "380870",
			configs: []string{
				"Zomboid/Server/Production.ini",
				"steamapps/workshop/appworkshop_108600.acf",
			},
			save:  "Zomboid/Saves/Multiplayer/Production/map_t.bin",
			stock: "media/maps/Muldraugh, KY/objects.lua",
			additional: []string{
				"Zomboid/db/Production.db",
				"Zomboid/Server/Production_SandboxVars.lua",
				"Zomboid/mods/LocalMod/mod.info",
				"steamapps/workshop/content/108600/123/mods/WorkshopMod/mod.info",
			},
		},
		{
			appID: "376030",
			configs: []string{
				"ShooterGame/Saved/Config/LinuxServer/GameUserSettings.ini",
				"ShooterGame/Saved/Config/LinuxServer/Game.ini",
				"ShooterGame/Content/Mods/123/Mod.info",
				"steamapps/workshop/appworkshop_346110.acf",
			},
			save:  "ShooterGame/Saved/SavedArks/TheIsland.ark",
			stock: "ShooterGame/Content/Maps/TheIslandSubMaps/TheIsland.umap",
			additional: []string{
				"ShooterGame/Saved/SavedArks/76561198000000000.arkprofile",
				"ShooterGame/Saved/SavedArks/123456789.arktribe",
				"ShooterGame/Saved/clusters/isolated/76561198000000000",
				"ShooterGame/Content/Mods/123.mod",
				"steamapps/workshop/content/346110/123/LinuxNoEditor/Custom.uasset",
			},
			credential: ".easywi-credentials/ark-admin-password",
		},
	}
	for _, tt := range tests {
		t.Run(tt.appID, func(t *testing.T) {
			previous := t.TempDir()
			live := t.TempDir()
			staged := t.TempDir()
			writeCS2BuildFixture(t, previous, tt.stock, "old example")
			writeCS2BuildFixture(t, live, tt.save, "private game state")
			writeCS2BuildFixture(t, live, tt.stock, "local edits to example")
			writeCS2BuildFixture(t, staged, tt.stock, "new example")
			defaultPath := filepath.Join(filepath.Dir(tt.configs[0]), "untouched.ini")
			for _, tree := range []string{previous, live} {
				writeCS2BuildFixture(t, tree, defaultPath, "old built-in config")
			}
			writeCS2BuildFixture(t, staged, defaultPath, "new built-in config")
			want := map[string]string{
				tt.save:     "private game state",
				tt.stock:    "new example",
				defaultPath: "new built-in config",
			}
			for _, path := range tt.configs {
				writeCS2BuildFixture(t, previous, path, "old default config")
				writeCS2BuildFixture(t, live, path, "private settings")
				writeCS2BuildFixture(t, staged, path, "new default config")
				want[path] = "private settings"
			}
			for _, path := range tt.additional {
				writeCS2BuildFixture(t, live, path, "additional private data")
				want[path] = "additional private data"
			}
			if tt.credential != "" {
				writeCS2BuildFixture(t, live, tt.credential, "instance credential")
				if err := os.Chmod(filepath.Join(live, tt.credential), 0600); err != nil {
					t.Fatal(err)
				}
				want[tt.credential] = "instance credential"
			}
			profile, supported := gameDepotProfile(tt.appID)
			if !supported {
				t.Fatal("expected native Steam update profile")
			}
			if err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), profile); err != nil {
				t.Fatal(err)
			}
			for path, content := range want {
				if got, err := os.ReadFile(filepath.Join(staged, path)); err != nil || string(got) != content {
					t.Errorf("%s: got %q with error %v, want %q", path, got, err, content)
				}
			}
			if tt.credential != "" {
				info, err := os.Stat(filepath.Join(staged, tt.credential))
				if err != nil {
					t.Fatal(err)
				}
				if info.Mode().Perm() != 0600 {
					t.Fatalf("staged credential has mode %o, want 0600", info.Mode().Perm())
				}
			}
		})
	}
}

func TestNativeCachedUpdateRejectsReplacedRuntimeFiles(t *testing.T) {
	tests := []struct {
		appID string
		path  string
	}{
		{appID: "896660", path: "valheim_server.x86_64"},
		{appID: "380870", path: "start-server.sh"},
		{appID: "380870", path: "ProjectZomboid64.json"},
		{appID: "380870", path: "jre64/lib/server/libjvm.so"},
		{appID: "376030", path: "ShooterGame/Binaries/Linux/ShooterGameServer"},
		{appID: "294420", path: "7DaysToDieServer.x86_64"},
	}
	for _, tt := range tests {
		t.Run(tt.path, func(t *testing.T) {
			previous, live, staged := t.TempDir(), t.TempDir(), t.TempDir()
			writeCS2BuildFixture(t, previous, tt.path, "old stock runtime")
			writeCS2BuildFixture(t, live, tt.path, "local modification")
			writeCS2BuildFixture(t, staged, tt.path, "new stock runtime")
			profile, supported := gameDepotProfile(tt.appID)
			if !supported {
				t.Fatal("expected native Steam update profile")
			}
			check := verifyUnmodifiedGameDepotRuntime(live, previous, os.Geteuid(), os.Getegid(), profile)
			merge := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), profile)
			if !errors.Is(check, errGameDepotRuntimeModified) || !errors.Is(merge, errGameDepotRuntimeModified) {
				t.Fatalf("expected a locally replaced runtime file to require a manual update, check=%v merge=%v", check, merge)
			}
			if got, err := os.ReadFile(filepath.Join(staged, tt.path)); err != nil || string(got) != "new stock runtime" {
				t.Fatalf("staging runtime unexpectedly changed: %q, %v", got, err)
			}
		})
	}
}

func TestSevenDaysCachedUpdateMergesXMLAndPreservesPrivateState(t *testing.T) {
	profile, supported := gameDepotProfile("294420")
	if !supported {
		t.Fatal("expected 7 Days to Die update profile")
	}
	const previousConfig = `<ServerSettings>
		<property name="SandboxCode" value="AAAJABJACJADJARFBNC" />
		<property name="ServerName" value="My Game Host" />
		<property name="ServerPort" value="26900" />
		<property name="GameName" value="Old default" />
		<property name="RetiredSetting" value="1" />
	</ServerSettings>`
	const stagedConfig = `<ServerSettings>
		<!-- Keep the new vendor's remarks about this property. -->
		<property name="SandboxCode" value="AAAJABJACJADJARFBNC" />
		<property name="ServerName" value="My Game Host" />
		<property name="ServerPort" value="26900" />
		<property name="GameName" value="New default" />
		<property name="NewSetting" value="3" />
	</ServerSettings>`
	const dataRoot = ".local/share/7DaysToDie"
	for _, changedRetiredSetting := range []bool{false, true} {
		name := "removed stock setting"
		if changedRetiredSetting {
			name = "removed custom setting"
		}
		t.Run(name, func(t *testing.T) {
			previous, live, staged := t.TempDir(), t.TempDir(), t.TempDir()
			liveConfig := strings.NewReplacer(
				`name="SandboxCode" value="AAAJABJACJADJARFBNC"`, `name="SandboxCode" value="AAADABDARLBUGBSFFZGBTFGCGGAFGDGGBFBNFCHFEXG"`,
				`name="ServerName" value="My Game Host"`, `name="ServerName" value="Garden &amp; &quot;Co.&quot;"`,
				`name="ServerPort" value="26900"`, `name="ServerPort" value="28000"`,
			).Replace(previousConfig)
			if changedRetiredSetting {
				liveConfig = strings.Replace(liveConfig, `name="RetiredSetting" value="1"`, `name="RetiredSetting" value="2"`, 1)
			}
			writeCS2BuildFixture(t, previous, sevenDaysConfig, previousConfig)
			writeCS2BuildFixture(t, live, sevenDaysConfig, liveConfig)
			writeCS2BuildFixture(t, staged, sevenDaysConfig, stagedConfig)
			writes := map[string]string{
				dataRoot + "/Saves/Navezgane/World/Region/r.0.0.7rg": "private save",
				dataRoot + "/GeneratedWorlds/Custom/biomes.png":      "generated world",
				dataRoot + "/Saves/serveradmin.xml":                  "private permissions",
				"Mods/CustomMod/Config/items.xml":                    "custom mod",
				".easywi-credentials/private-game-password":          "instance credential",
			}
			for path, content := range writes {
				writeCS2BuildFixture(t, live, path, content)
			}
			const stockPath = "Mods/0_TFP_Harmony/ModInfo.xml"
			for _, tree := range []string{previous, live} {
				writeCS2BuildFixture(t, tree, stockPath, "old stock mod metadata")
			}
			writeCS2BuildFixture(t, staged, stockPath, "new stock mod metadata")
			err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), profile)
			raw, readErr := os.ReadFile(filepath.Join(staged, sevenDaysConfig))
			if readErr != nil {
				t.Fatal(readErr)
			}
			if before, err := os.ReadFile(filepath.Join(live, sevenDaysConfig)); err != nil || string(before) != liveConfig {
				t.Fatalf("live XML changed: %q, %v", before, err)
			}
			if changedRetiredSetting {
				if err == nil || !strings.Contains(err.Error(), "RetiredSetting") {
					t.Fatalf("expected the removed customized setting to block activation, got %v", err)
				}
				if string(raw) != stagedConfig {
					t.Fatal("failed merge changed the staged XML")
				}
				for path := range writes {
					if _, err := os.Lstat(filepath.Join(staged, path)); !os.IsNotExist(err) {
						t.Fatalf("failed merge copied private data at %s: %v", path, err)
					}
				}
				return
			}
			if err != nil {
				t.Fatal(err)
			}
			if !strings.Contains(string(raw), "<!-- Keep the new vendor's remarks about this property. -->") {
				t.Fatal("merged XML lost a comment from the staged file")
			}
			var settings struct {
				Properties []struct {
					Name  string `xml:"name,attr"`
					Value string `xml:"value,attr"`
				} `xml:"property"`
			}
			if err := xml.Unmarshal(raw, &settings); err != nil {
				t.Fatal(err)
			}
			want := map[string]string{
				"SandboxCode": "AAADABDARLBUGBSFFZGBTFGCGGAFGDGGBFBNFCHFEXG",
				"ServerName":  `Garden & "Co."`,
				"ServerPort":  "28000",
				"GameName":    "New default",
				"NewSetting":  "3",
			}
			for _, setting := range settings.Properties {
				value, exists := want[setting.Name]
				if !exists || setting.Value != value {
					t.Errorf("unexpected merged XML property %q = %q", setting.Name, setting.Value)
				}
				delete(want, setting.Name)
			}
			if len(want) != 0 {
				t.Fatalf("missing merged XML properties: %v", want)
			}
			writes[stockPath] = "new stock mod metadata"
			for path, content := range writes {
				if got, err := os.ReadFile(filepath.Join(staged, path)); err != nil || string(got) != content {
					t.Errorf("%s: got %q with error %v, want %q", path, got, err, content)
				}
			}
		})
	}
}

func TestSevenDaysCachedUpdateRequiresRegularInstanceConfig(t *testing.T) {
	profile, supported := gameDepotProfile("294420")
	if !supported {
		t.Fatal("expected 7 Days to Die update profile")
	}
	const config = `<ServerSettings><property name="SandboxCode" value="AAAJABJACJADJARFBNC" /></ServerSettings>`
	previous, live, staged := t.TempDir(), t.TempDir(), t.TempDir()
	writeCS2BuildFixture(t, previous, sevenDaysConfig, config)
	writeCS2BuildFixture(t, staged, sevenDaysConfig, config)
	if err := os.Mkdir(filepath.Join(live, sevenDaysConfig), 0750); err != nil {
		t.Fatal(err)
	}
	if err := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), profile); err == nil || !strings.Contains(err.Error(), "must be a regular file") {
		t.Fatalf("expected the instance config to be rejected as non-regular, got %v", err)
	}
}

func TestRustCachedUpdateRejectsModifiedShippedRuntimeFiles(t *testing.T) {
	profile, supported := gameDepotProfile("258550")
	if !supported {
		t.Fatal("expected Rust update profile")
	}
	const assembly = "RustDedicated_Data/Managed/Assembly-CSharp.dll"
	for _, scenario := range []string{"modified", "removed", "retyped", "retargeted", "unchanged symlink", "collision"} {
		t.Run(scenario, func(t *testing.T) {
			previous, live, staged := t.TempDir(), t.TempDir(), t.TempDir()
			assemblyDir := filepath.Dir(assembly)
			switch scenario {
			case "retargeted", "unchanged symlink":
				for _, tree := range []string{previous, live} {
					writeCS2BuildFixture(t, tree, filepath.Join(assemblyDir, "steam.dll"), "same steam code")
				}
				target := "steam.dll"
				if scenario == "retargeted" {
					target = "plugin.dll"
					writeCS2BuildFixture(t, live, filepath.Join(assemblyDir, target), "plugin code")
				}
				if err := os.Symlink("steam.dll", filepath.Join(previous, assembly)); err != nil {
					t.Fatal(err)
				}
				if err := os.Symlink(target, filepath.Join(live, assembly)); err != nil {
					t.Fatal(err)
				}
			case "collision":
				writeCS2BuildFixture(t, live, assembly, "conflicting extension")
			default:
				writeCS2BuildFixture(t, previous, assembly, "stock")
				writeCS2BuildFixture(t, live, filepath.Join(assemblyDir, "plugin.dll"), "plugin code")
				switch scenario {
				case "modified":
					writeCS2BuildFixture(t, live, assembly, "patch")
				case "retyped":
					if err := os.Symlink("plugin.dll", filepath.Join(live, assembly)); err != nil {
						t.Fatal(err)
					}
				}
			}
			writeCS2BuildFixture(t, staged, assembly, "fresh steam build")
			check := verifyUnmodifiedGameDepotRuntime(live, previous, os.Geteuid(), os.Getegid(), profile)
			merge := mergeGameDepotOverlay(live, previous, staged, os.Geteuid(), os.Getegid(), profile)
			switch scenario {
			case "unchanged symlink":
				if check != nil || merge != nil {
					t.Fatalf("expected unchanged runtime to pass, check=%v merge=%v", check, merge)
				}
			case "collision":
				if check != nil || !errors.Is(merge, errGameDepotRuntimeModified) {
					t.Fatalf("expected local extension with a new Steam name to require a manual update, check=%v merge=%v", check, merge)
				}
			default:
				if !errors.Is(check, errGameDepotRuntimeModified) || !errors.Is(merge, errGameDepotRuntimeModified) {
					t.Fatalf("expected manual update to be required, check=%v merge=%v", check, merge)
				}
			}
			if got, err := os.ReadFile(filepath.Join(staged, assembly)); err != nil || string(got) != "fresh steam build" {
				t.Fatalf("staging runtime unexpectedly changed: %q, %v", got, err)
			}
		})
	}
}

func writeCS2BuildFixture(t *testing.T, root, name, contents string) {
	t.Helper()
	target := filepath.Join(root, name)
	if err := os.MkdirAll(filepath.Dir(target), 0750); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(target, []byte(contents), 0640); err != nil {
		t.Fatal(err)
	}
}
