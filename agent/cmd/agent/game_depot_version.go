package main

import (
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"strings"
)

const (
	steamAppInfoLimit  = 8 << 20
	steamManifestLimit = 1 << 20
	steamKVMaxDepth    = 64
)

// steamPublicDepotBuild reads a public build from the requested app_info_print object.
func steamPublicDepotBuild(output, appID string) (string, error) {
	if !steamDecimalID(appID, 32) {
		return "", errors.New("invalid Steam app ID")
	}
	if len(output) > steamAppInfoLimit {
		return "", errors.New("size of Steam app info exceeds the limit")
	}
	output = stripANSIString(output)
	var build string
	for offset := 0; offset < len(output); {
		line, next := steamAppInfoLine(output, offset)
		offset = next
		if line >= len(output) || output[line] != '"' {
			continue
		}
		reader := steamDepotKV{input: output, offset: line}
		root, err := reader.next()
		if err != nil || root.kind != 's' || !steamDecimalID(root.text, 32) {
			continue
		}
		opening, err := reader.next()
		if err != nil || opening.kind != '{' {
			continue
		}
		var path []string
		var fields map[string]string
		if root.text == appID {
			if build != "" {
				return "", errors.New("duplicate Steam app info object")
			}
			path = []string{"depots", "branches", "public"}
			fields = map[string]string{"buildid": ""}
		}
		if err := reader.object(path, fields, 1); err != nil {
			return "", fmt.Errorf("invalid Steam app info: %w", err)
		}
		offset = reader.offset
		if root.text == appID {
			build = fields["buildid"]
			if !steamDecimalID(build, 64) {
				return "", errors.New("missing or invalid public build ID in Steam app info")
			}
		}
	}
	if build == "" {
		return "", errors.New("requested app is missing from Steam app info")
	}
	return build, nil
}

func steamAppInfoLine(output string, offset int) (start, next int) {
	line := output[offset:]
	end := strings.IndexAny(line, "\r\n")
	if end < 0 {
		end = len(line)
	}
	line = line[:end]
	trimmed := strings.TrimLeft(line, " \t")
	trimmed = strings.TrimLeft(strings.TrimPrefix(trimmed, "Steam>"), " \t")
	return offset + len(line) - len(trimmed), offset + end + 1
}

// steamInstalledDepotBuild verifies the installed app manifest under the installation root.
func steamInstalledDepotBuild(root, appID string) (string, error) {
	if !steamDecimalID(appID, 32) {
		return "", errors.New("invalid Steam app ID")
	}
	install, err := os.OpenRoot(root)
	if err != nil {
		return "", fmt.Errorf("open Steam installation root: %w", err)
	}
	defer func() { _ = install.Close() }()
	steamapps, err := install.Lstat("steamapps")
	if err != nil {
		return "", fmt.Errorf("inspect steamapps directory: %w", err)
	}
	if !steamapps.IsDir() {
		return "", errors.New("steamapps is not an installation directory")
	}
	path := filepath.Join("steamapps", "appmanifest_"+appID+".acf")
	info, err := install.Lstat(path)
	if err != nil {
		return "", fmt.Errorf("inspect Steam app manifest: %w", err)
	}
	if !info.Mode().IsRegular() || info.Size() > steamManifestLimit {
		return "", errors.New("expected a regular Steam app manifest within the size limit")
	}
	file, err := install.Open(path)
	if err != nil {
		return "", fmt.Errorf("open Steam app manifest: %w", err)
	}
	defer func() { _ = file.Close() }()
	opened, err := file.Stat()
	if err != nil {
		return "", fmt.Errorf("verify Steam app manifest: %w", err)
	}
	if !os.SameFile(info, opened) || !opened.Mode().IsRegular() {
		return "", errors.New("contents of the Steam app manifest changed while opening it")
	}
	contents, err := io.ReadAll(io.LimitReader(file, steamManifestLimit+1))
	if err != nil {
		return "", fmt.Errorf("read Steam app manifest: %w", err)
	}
	if len(contents) > steamManifestLimit {
		return "", errors.New("size of the Steam app manifest exceeds the limit")
	}
	reader := steamDepotKV{input: strings.TrimPrefix(string(contents), "\xef\xbb\xbf")}
	label, err := reader.next()
	if err != nil || label.kind != 's' || !strings.EqualFold(label.text, "AppState") {
		return "", errors.New("missing AppState object in the Steam app manifest")
	}
	opening, err := reader.next()
	if err != nil || opening.kind != '{' {
		return "", errors.New("invalid Steam AppState object")
	}
	fields := map[string]string{"appid": "", "buildid": ""}
	if err := reader.object(nil, fields, 1); err != nil {
		return "", fmt.Errorf("invalid Steam app manifest: %w", err)
	}
	if _, err := reader.next(); !errors.Is(err, io.EOF) {
		return "", errors.New("unexpected data after Steam AppState object")
	}
	if fields["appid"] != appID || !steamDecimalID(fields["buildid"], 64) {
		return "", errors.New("unexpected app ID or build format in the Steam app manifest")
	}
	return fields["buildid"], nil
}

func steamDecimalID(value string, bits int) bool {
	if value == "" || len(value) > 20 || value[0] == '0' {
		return false
	}
	_, err := strconv.ParseUint(value, 10, bits)
	return err == nil
}

type steamDepotKVToken struct {
	kind byte
	text string
}

type steamDepotKV struct {
	input  string
	offset int
}

func (reader *steamDepotKV) object(path []string, fields map[string]string, depth int) error {
	if depth > steamKVMaxDepth {
		return errors.New("too many nested Steam KeyValues objects")
	}
	selectedBranch := false
	for {
		key, err := reader.next()
		if err != nil {
			return fmt.Errorf("read Steam KeyValues key: %w", err)
		}
		if key.kind == '}' {
			return nil
		}
		if key.kind != 's' {
			return errors.New("expected a Steam KeyValues key")
		}
		value, err := reader.next()
		if err != nil {
			return fmt.Errorf("read Steam KeyValues value: %w", err)
		}
		if len(path) > 0 && strings.EqualFold(key.text, path[0]) {
			if selectedBranch || value.kind != '{' {
				return errors.New("invalid or duplicate Steam KeyValues branch")
			}
			selectedBranch = true
			if err := reader.object(path[1:], fields, depth+1); err != nil {
				return err
			}
			continue
		}
		if len(path) == 0 && fields != nil {
			field := strings.ToLower(key.text)
			if previous, selected := fields[field]; selected {
				if previous != "" || value.kind != 's' || value.text == "" {
					return errors.New("invalid or duplicate Steam KeyValues field")
				}
				fields[field] = value.text
				continue
			}
		}
		switch value.kind {
		case '{':
			if err := reader.object(nil, nil, depth+1); err != nil {
				return err
			}
		case 's':
		default:
			return errors.New("expected a Steam KeyValues value")
		}
	}
}

func (reader *steamDepotKV) next() (steamDepotKVToken, error) {
	for reader.offset < len(reader.input) {
		start := reader.offset
		reader.offset++
		switch reader.input[start] {
		case ' ', '\t', '\r', '\n':
			continue
		case '{', '}':
			return steamDepotKVToken{kind: reader.input[start]}, nil
		case '"':
			text, err := reader.quoted()
			return steamDepotKVToken{kind: 's', text: text}, err
		case '/':
			if reader.offset < len(reader.input) && reader.input[reader.offset] == '/' {
				if end := strings.IndexAny(reader.input[reader.offset:], "\r\n"); end >= 0 {
					reader.offset += end
					continue
				}
				reader.offset = len(reader.input)
				break
			}
			fallthrough
		default:
			for reader.offset < len(reader.input) && !strings.ContainsRune(" \t\r\n\"{}", rune(reader.input[reader.offset])) {
				reader.offset++
			}
			return steamDepotKVToken{kind: 's', text: reader.input[start:reader.offset]}, nil
		}
	}
	return steamDepotKVToken{}, io.EOF
}

func (reader *steamDepotKV) quoted() (string, error) {
	start := reader.offset
	var decoded strings.Builder
	for reader.offset < len(reader.input) {
		pos := reader.offset
		reader.offset++
		switch reader.input[pos] {
		case '"':
			if decoded.Len() == 0 {
				return reader.input[start:pos], nil
			}
			decoded.WriteString(reader.input[start:pos])
			return decoded.String(), nil
		case '\\':
			if reader.offset < len(reader.input) && strings.ContainsRune("\\\"", rune(reader.input[reader.offset])) {
				decoded.WriteString(reader.input[start:pos])
				decoded.WriteByte(reader.input[reader.offset])
				reader.offset++
				start = reader.offset
			}
		}
	}
	return "", errors.New("unterminated Steam KeyValues string")
}
