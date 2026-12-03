//go:build linux

package main

import (
	"errors"
	"fmt"
	"io"
	"os"
	"regexp"
	"strconv"
	"strings"
	"unicode"

	"golang.org/x/sys/unix"
)

func ensureBohemiaSharedConfig(instanceDir string, payload map[string]any) error {
	if payloadValue(payload, "bohemia_shared_config") != "true" {
		return nil
	}
	game := payloadValue(payload, "game_key")
	if game != "dayz" && game != "arma3" {
		return errors.New("invalid Bohemia shared gameserver profile")
	}
	roles := []string{"game", "query", "steam_master", "voice_reserved", "battleye"}
	if game == "dayz" {
		roles = []string{"game", "steam_network", "client", "query"}
	}
	port, err := bohemiaSharedBasePort(payload, roles)
	if err != nil {
		return err
	}
	limit, err := strconv.Atoi(payloadValue(payload, "bohemia_player_limit"))
	if err != nil || limit < 1 {
		return errors.New("the Bohemia shared gameserver needs a positive player limit")
	}
	fields := []bohemiaManagedSetting{{key: "maxPlayers", limit: limit, cap: true}}
	name, title := "server.cfg", "Arma 3"
	if game == "dayz" {
		name, title = "serverDZ.cfg", "DayZ"
		fields = append(fields, bohemiaManagedSetting{key: "clientPort", limit: port + 2}, bohemiaManagedSetting{key: "steamQueryPort", limit: port + 3})
	}

	root, err := os.OpenRoot(instanceDir)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	dir, err := root.Open(".")
	if err != nil {
		return err
	}
	defer func() { _ = dir.Close() }()
	owner, err := dir.Stat()
	if err != nil {
		return err
	}
	current, mode, err := readBohemiaSharedConfig(dir, owner, name)
	if errors.Is(err, os.ErrNotExist) {
		if game == "dayz" {
			return errors.New("the DayZ shared gameserver is missing its serverDZ.cfg mission configuration")
		}
		hostname := safeBohemiaHostName(parseEnvVars(payload)["SERVER_NAME"], title)
		current = fmt.Sprintf("hostname = %q;\n", hostname)
	} else if err != nil {
		return err
	}
	next, err := configureBohemiaSharedSettings(current, fields)
	if err != nil {
		return fmt.Errorf("validate %s: %w", name, err)
	}
	if next == current && mode == 0o600 {
		return nil
	}
	return publishInstanceRootFile(root, name, strings.NewReader(next), 0o600, owner)
}

func readBohemiaSharedConfig(dir *os.File, owner os.FileInfo, name string) (string, os.FileMode, error) {
	handle, err := openGameDepotOverlayChild(int(dir.Fd()), name, unix.O_PATH)
	if err != nil {
		return "", 0, err
	}
	defer func() { _ = handle.Close() }()
	info, err := handle.Stat()
	if err != nil {
		return "", 0, err
	}
	if !info.Mode().IsRegular() {
		return "", 0, fmt.Errorf("the shared gameserver %s must be a regular file", name)
	}
	ownerID, _ := fileOwnerIDs(owner)
	file, err := (gameDepotOverlay{uid: ownerID}).openOwnedFile(handle, info)
	if err != nil {
		return "", 0, err
	}
	defer func() { _ = file.Close() }()
	const maxConfigSize = 1 << 20
	content, err := io.ReadAll(io.LimitReader(file, maxConfigSize+1))
	if err != nil {
		return "", 0, err
	}
	if len(content) > maxConfigSize {
		return "", 0, fmt.Errorf("the shared gameserver %s exceeds the size limit", name)
	}
	if err := verifyGameDepotOverlayFile(file, info); err != nil {
		return "", 0, err
	}
	return string(content), info.Mode().Perm(), nil
}

func bohemiaSharedBasePort(payload map[string]any, roles []string) (int, error) {
	raw, _ := payload["port_reservations"].([]any)
	allocated := make(map[string]int, len(roles))
	for _, entry := range raw {
		reservation, ok := entry.(map[string]any)
		if !ok {
			continue
		}
		role := payloadValue(reservation, "role")
		port, err := strconv.Atoi(payloadValue(reservation, "port"))
		if err != nil || payloadValue(reservation, "protocol") != "udp" || port < 1 || port > 65535 {
			continue
		}
		if _, alreadySet := allocated[role]; alreadySet {
			return 0, fmt.Errorf("duplicate UDP reservation for the shared gameserver port %s", role)
		}
		allocated[role] = port
	}
	base := allocated["game"]
	for index, role := range roles {
		if base == 0 || allocated[role] != base+index {
			return 0, fmt.Errorf("the shared gameserver needs a consecutive UDP reservation for %s", role)
		}
	}
	return base, nil
}

func safeBohemiaHostName(value, defaultTitle string) string {
	value = strings.TrimSpace(strings.Map(func(r rune) rune {
		if unicode.IsControl(r) || r == '"' || r == '\\' {
			return -1
		}
		return r
	}, value))
	if value == "" {
		return "Easy-Wi " + defaultTitle
	}
	return value
}

type bohemiaManagedSetting struct {
	key   string
	limit int
	cap   bool
}

var bohemiaConfigToken = regexp.MustCompile(`(?s:/\*.*?\*/)|//[^\r\n]*|"(?:[^"\\]|\\.|"")*"|[A-Za-z_][A-Za-z_0-9]*|[0-9]+|[^ \t\r\n]`)

func bohemiaConfigTokens(config string) [][]int {
	tokens := bohemiaConfigToken.FindAllStringIndex(config, -1)
	filtered := tokens[:0]
	for _, token := range tokens {
		value := config[token[0]:token[1]]
		if !strings.HasPrefix(value, "//") && !strings.HasPrefix(value, "/*") {
			filtered = append(filtered, token)
		}
	}
	return filtered
}

// Inspect only root-level assignments. Keep mission classes, comments and other
// settings intact, including commented example values for the managed ports.
func configureBohemiaSharedSettings(config string, fields []bohemiaManagedSetting) (string, error) {
	tokens := bohemiaConfigTokens(config)
	seen := make(map[string]bool, len(fields))
	depth, written := 0, 0
	var result strings.Builder
	for index := 0; index < len(tokens); index++ {
		token := tokens[index]
		key := config[token[0]:token[1]]
		switch key {
		case "#":
			return "", errors.New("preprocessor directives cannot override managed gameserver settings")
		case "{":
			depth++
		case "}":
			depth--
		case `"`:
			return "", errors.New("the gameserver configuration has an unterminated string")
		case "/":
			if strings.HasPrefix(config[token[0]:], "/*") {
				return "", errors.New("the gameserver configuration has an unterminated comment")
			}
		}
		if depth < 0 {
			return "", errors.New("the gameserver configuration has unbalanced class braces")
		}
		if depth != 0 {
			continue
		}
		for _, field := range fields {
			if !strings.EqualFold(key, field.key) {
				continue
			}
			if seen[field.key] || index+3 >= len(tokens) || bohemiaTokenValue(config, tokens[index+1]) != "=" ||
				bohemiaTokenValue(config, tokens[index+3]) != ";" {
				return "", fmt.Errorf("the managed setting %s needs a single numeric assignment", field.key)
			}
			span := tokens[index+2]
			current, err := strconv.Atoi(bohemiaTokenValue(config, span))
			if err != nil {
				return "", fmt.Errorf("the managed setting %s must be numeric", field.key)
			}
			next := field.limit
			if field.cap && current > 0 && current <= field.limit {
				next = current
			}
			result.WriteString(config[written:span[0]])
			result.WriteString(strconv.Itoa(next))
			seen[field.key], written = true, span[1]
			index += 3
			break
		}
	}
	if depth != 0 {
		return "", errors.New("the gameserver configuration has unbalanced class braces")
	}
	result.WriteString(config[written:])
	newline := "\n"
	if strings.Contains(config, "\r\n") {
		newline = "\r\n"
	}
	for _, field := range fields {
		if !seen[field.key] {
			if result.Len() > 0 && !strings.HasSuffix(result.String(), "\n") {
				result.WriteString(newline)
			}
			fmt.Fprintf(&result, "%s = %d;%s", field.key, field.limit, newline)
		}
	}
	return result.String(), nil
}

func bohemiaTokenValue(config string, span []int) string {
	return config[span[0]:span[1]]
}
