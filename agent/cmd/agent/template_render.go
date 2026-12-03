package main

import (
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"runtime"
	"strings"
	"unicode"
	"unicode/utf8"

	"github.com/anmitsu/go-shlex"
)

var templateVariableRegex = regexp.MustCompile(`\{\{\s*([A-Za-z0-9_:-]+)\s*}}`)

const (
	valheimDepotPassword = `"${easywi_valheim_password:?}"`
	zomboidDepotPassword = `"${easywi_zomboid_password:?}"`
	arkDepotPassword     = `"${easywi_ark_password:?}"`
)

func renderTemplateStrict(template string, values map[string]string) (string, error) {
	matches := templateVariableRegex.FindAllStringSubmatch(template, -1)
	for _, match := range matches {
		if _, ok := values[match[1]]; !ok {
			return "", fmt.Errorf("missing template variable %s", match[1])
		}
	}
	for _, match := range matches {
		template = strings.ReplaceAll(template, match[0], values[match[1]])
	}
	return template, nil
}

func renderGameserverCommand(template string, values map[string]string) (string, error) {
	if runtime.GOOS == "windows" {
		return renderTemplateStrict(template, values)
	}
	var rendered strings.Builder
	var quote byte
	last := 0
	for _, match := range templateVariableRegex.FindAllStringSubmatchIndex(template, -1) {
		literal := template[last:match[0]]
		rendered.WriteString(literal)
		quote = shellQuoteAfter(literal, quote)
		key := template[match[2]:match[3]]
		if key == "ark-session:SERVER_NAME" {
			if quote != 0 {
				return "", fmt.Errorf("ARK session name argument must be unquoted")
			}
			rendered.WriteString(shellEscape(arkSessionName(values["SERVER_NAME"])))
			last = match[1]
			continue
		}
		if name, ok := strings.CutPrefix(key, "depot-password:"); ok {
			if quote != 0 {
				return "", fmt.Errorf("depot credential arguments must be unquoted")
			}
			valueKey := name
			if name == "ARK_ADMIN_PASSWORD" {
				valueKey = "ADMIN_PASSWORD"
			}
			arg, err := renderDepotPassword(name, values[valueKey])
			if err != nil {
				return "", err
			}
			rendered.WriteString(arg)
			last = match[1]
			continue
		}
		argName, quoteArgument := strings.CutPrefix(key, "arg:")
		if quoteArgument {
			key = argName
		}
		value, ok := values[key]
		if !ok {
			return "", fmt.Errorf("missing template variable %s", key)
		}
		if quoteArgument {
			if quote == 0 {
				value = shellEscape(value)
			} else {
				value = shellPathInQuote(value, quote)
			}
		} else if filepath.IsAbs(value) {
			switch key {
			case "INSTANCE_DIR", "INSTALL_DIR", "GAME_DIR", "instance_dir", "install_path", "game_dir", "SERVER_DIR", "USER_HOME_DIR", "HOME_DIR":
				value = shellPathInQuote(value, quote)
			}
		}
		rendered.WriteString(value)
		last = match[1]
	}
	rendered.WriteString(template[last:])
	return rendered.String(), nil
}

func arkSessionName(value string) string {
	cleaned := strings.TrimSpace(strings.Map(func(r rune) rune {
		if unicode.IsControl(r) || strings.ContainsRune("?#%=\\", r) {
			return ' '
		}
		return r
	}, value))
	if cleaned == "" {
		return "Easy-Wi ARK"
	}
	return cleaned
}

func renderDepotPassword(key, value string) (string, error) {
	var generated string
	switch key {
	case "SERVER_PASSWORD":
		generated = valheimDepotPassword
	case "ADMIN_PASSWORD":
		generated = zomboidDepotPassword
	case "ARK_ADMIN_PASSWORD":
		generated = arkDepotPassword
	default:
		return "", fmt.Errorf("unknown depot credential %s", key)
	}
	if strings.ContainsAny(value, "\x00\r\n") {
		return "", fmt.Errorf("invalid depot credential %s", key)
	}
	trimmed := strings.TrimSpace(value)
	if trimmed == "" || (key == "SERVER_PASSWORD" && utf8.RuneCountInString(trimmed) < 5) ||
		strings.EqualFold(trimmed, "change-me") || strings.HasPrefix(trimmed, "{{secret:") {
		return generated, nil
	}
	if key == "ARK_ADMIN_PASSWORD" && strings.IndexFunc(value, func(r rune) bool {
		return !strings.ContainsRune("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._-", r)
	}) >= 0 {
		return generated, nil
	}
	return shellEscape(value), nil
}

const depotPasswordFunction = `easywi_game_password() (
    umask 077
    directory=.easywi-credentials
    file="$directory/$1"
    mkdir -p -- "$directory" || exit 1
    [[ ! -L "$directory" && -O "$directory" ]] || exit 1
    if [[ ! -e "$file" && ! -L "$file" ]]; then
        temp=$(mktemp "$directory/.password-XXXXXXXX") || exit 1
        trap 'rm -f -- "$temp"' EXIT
        password=$(od -An -N 18 -t x1 /dev/urandom | tr -d '[:space:]') || exit 1
        [[ "$password" =~ ^[0-9a-f]{36}$ ]] || exit 1
        printf '%s\n' "$password" > "$temp" || exit 1
        if ! ln -T -- "$temp" "$file" 2>/dev/null && [[ ! -f "$file" ]]; then
            exit 1
        fi
    fi
    [[ -f "$file" && ! -L "$file" && -O "$file" ]] || exit 1
    IFS= read -r password < "$file" || exit 1
    [[ "$password" =~ ^[0-9a-f]{36}$ ]] || exit 1
    printf '%s' "$password"
)
`

func depotPasswordSetup(command string) string {
	var assignments strings.Builder
	if strings.Contains(command, valheimDepotPassword) {
		assignments.WriteString("easywi_valheim_password=$(easywi_game_password valheim-password) || exit 1\n")
	}
	if strings.Contains(command, zomboidDepotPassword) {
		assignments.WriteString("easywi_zomboid_password=$(easywi_game_password zomboid-admin-password) || exit 1\n")
	}
	if strings.Contains(command, arkDepotPassword) {
		assignments.WriteString("easywi_ark_password=$(easywi_game_password ark-admin-password) || exit 1\n")
	}
	if assignments.Len() == 0 {
		return ""
	}
	return depotPasswordFunction + assignments.String()
}

func shellQuoteAfter(text string, quote byte) byte {
	for i := 0; i < len(text); i++ {
		char := text[i]
		if char == '\\' && quote != '\'' {
			i++
		} else if quote != 0 && char == quote {
			quote = 0
		} else if quote == 0 && (char == '\'' || char == '"') {
			quote = char
		}
	}
	return quote
}

func shellPathInQuote(path string, quote byte) string {
	switch quote {
	case '\'':
		return strings.ReplaceAll(path, "'", "'\"'\"'")
	case '"':
		escaped := shellPathArgument(path)
		if escaped == path {
			return path
		}
		return `"` + escaped + `"`
	default:
		return shellPathArgument(path)
	}
}

func shellPathArgument(path string) string {
	for _, r := range path {
		switch {
		case r >= 'a' && r <= 'z', r >= 'A' && r <= 'Z', r >= '0' && r <= '9', strings.ContainsRune("/._-+@:", r):
			continue
		default:
			return shellEscape(path)
		}
	}
	return path
}

func writeStartScript(instanceDir, startCommand string) (string, error) {
	return writeStartScriptInGameDir(instanceDir, instanceDir, startCommand)
}

func writeStartScriptInGameDir(scriptHome, gameDir, startCommand string) (string, error) {
	if scriptHome == "" || gameDir == "" {
		return "", fmt.Errorf("missing instance directory")
	}
	if startCommand == "" {
		return "", fmt.Errorf("missing start command")
	}

	if runtime.GOOS == "windows" {
		scriptDir := filepath.Join(scriptHome, "_easywi")
		if err := ensureInstanceDir(scriptDir); err != nil {
			return "", err
		}
		scriptPath := filepath.Join(scriptDir, "start.bat")
		content := fmt.Sprintf("@echo off\r\ncd /d \"%s\"\r\n%s\r\n", gameDir, startCommand)
		if err := os.WriteFile(scriptPath, []byte(content), instanceFileMode); err != nil {
			return "", fmt.Errorf("write start script: %w", err)
		}
		return scriptPath, nil
	}

	scriptName := filepath.Join("_easywi", "start.sh")
	// Write the command directly — do NOT use "bash -lc <double-quoted-string>"
	// because the outer bash would expand $1/$2/$3 etc. from any shell function
	// bodies in the command before the inner shell ever sees them.
	content := fmt.Sprintf("#!/bin/bash\ncd -- %s || exit 1\n%s%s\n", shellEscape(gameDir), depotPasswordSetup(startCommand), startCommand)
	if err := publishInstanceFile(scriptHome, scriptName, strings.NewReader(content), 0750); err != nil {
		return "", fmt.Errorf("write start script: %w", err)
	}

	return "/bin/bash " + systemdExecArgument(filepath.Join(scriptHome, scriptName)), nil
}

func maskSensitiveValues(input string, values map[string]string) string {
	if input == "" || len(values) == 0 {
		return input
	}

	masked := input
	for key, value := range values {
		if value == "" {
			continue
		}
		if !isSensitiveKey(key) {
			continue
		}
		masked = strings.ReplaceAll(masked, shellEscape(value), "****")
		masked = strings.ReplaceAll(masked, value, "****")
	}
	return masked
}

func isSensitiveKey(key string) bool {
	normalized := strings.ToUpper(key)
	indicators := []string{"PASSWORD", "TOKEN", "SECRET", "KEY", "RCON", "GSLT"}
	for _, indicator := range indicators {
		if strings.Contains(normalized, indicator) {
			return true
		}
	}
	return false
}

func validateBinaryExists(instanceDir, startCommand string) error {
	binaryToken := extractFirstCommandToken(startCommand)
	if binaryToken == "" {
		return nil
	}
	if strings.HasPrefix(binaryToken, "-") || strings.HasPrefix(binaryToken, "+") {
		return nil
	}
	// Shell builtins such as cd are handled by the generated shell script and
	// must never be resolved as instance-relative binaries like /home/gs36/cd.
	if isShellBuiltinToken(binaryToken) {
		return nil
	}
	if !strings.Contains(binaryToken, "/") && !filepath.IsAbs(binaryToken) {
		if _, err := exec.LookPath(binaryToken); err == nil {
			return nil
		}
	}
	binaryPath := resolveBinaryPath(instanceDir, binaryToken)
	if binaryPath == "" {
		return nil
	}
	if !pathExists(binaryPath) {
		return fmt.Errorf("missing binary %q (resolved to %s)", binaryToken, binaryPath)
	}
	return nil
}

func extractFirstCommandToken(command string) string {
	if command == "" {
		return ""
	}
	fields := commandWords(command)
	for i := 0; i < len(fields); i++ {
		token := normalizeCommandToken(fields[i])
		if token == "" || token == ";" || token == "&&" || token == "||" {
			continue
		}
		// Shell function declarations (e.g. "set_property() {") are not binaries.
		if strings.Contains(token, "(") {
			return ""
		}
		if isShellAssignmentToken(token) {
			continue
		}
		if isShellBuiltinToken(token) {
			if commandTokenConsumesNextArgument(token) && i+1 < len(fields) {
				i++
			}
			continue
		}
		return token
	}
	return ""
}

func commandWords(command string) []string {
	if runtime.GOOS != "windows" {
		if words, err := shlex.Split(command, true); err == nil {
			return words
		}
	}
	return strings.Fields(command)
}

func normalizeCommandToken(token string) string {
	token = strings.TrimSpace(token)
	token = strings.Trim(token, "\"'")
	token = strings.TrimRight(token, ";")
	return strings.TrimSpace(token)
}

func isShellAssignmentToken(token string) bool {
	if strings.HasPrefix(token, "=") || !strings.Contains(token, "=") {
		return false
	}
	name, _, _ := strings.Cut(token, "=")
	if name == "" {
		return false
	}
	for i, r := range name {
		if r == '_' || r >= 'A' && r <= 'Z' || r >= 'a' && r <= 'z' || i > 0 && r >= '0' && r <= '9' {
			continue
		}
		return false
	}
	return true
}

func isShellBuiltinToken(token string) bool {
	switch token {
	case "cd", "export", "set", "unset", "ulimit", "umask", "shift", "alias", "unalias", "source", ".", "true", "false", "local", "readonly", "command", "exec":
		return true
	default:
		return false
	}
}

func commandTokenConsumesNextArgument(token string) bool {
	switch token {
	case "cd", "source", ".", "umask", "ulimit":
		return true
	default:
		return false
	}
}

func resolveBinaryPath(instanceDir, token string) string {
	trimmed := strings.Trim(token, "\"'")
	if trimmed == "" {
		return ""
	}
	trimmed = strings.TrimPrefix(trimmed, "./")
	if filepath.IsAbs(trimmed) {
		return trimmed
	}
	return filepath.Join(instanceDir, trimmed)
}
