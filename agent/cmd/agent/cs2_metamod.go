package main

import (
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
)

const metamodSearchPath = "csgo/addons/metamod"

var gameInfoLexemes = regexp.MustCompile(`//[^\r\n]*|(?s:/\*.*?\*/)|"(?:\\.|[^"\\])*"|[{}]|[^\s{}"]+`)

type gameInfoToken struct {
	value  string
	offset int
	brace  bool
}

func reapplyCS2MetamodSearchPath(instanceDir string) error {
	root, err := os.OpenRoot(instanceDir)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	info, err := root.Stat(filepath.Join("game", "csgo", "addons", "metamod", "bin"))
	if os.IsNotExist(err) {
		return nil
	}
	if err != nil || !info.IsDir() {
		return err
	}
	return ensureCS2MetamodSearchPath(instanceDir)
}

func ensureCS2MetamodSearchPath(instanceDir string) error {
	const maxGameInfoSize = 1 << 20
	name := filepath.Join("game", "csgo", "gameinfo.gi")
	root, err := os.OpenRoot(instanceDir)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()

	info, err := root.Lstat(name)
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Size() > maxGameInfoSize {
		return fmt.Errorf("expected a regular gameinfo.gi smaller than %d bytes", maxGameInfoSize)
	}
	file, err := root.Open(name)
	if err != nil {
		return err
	}
	data, readErr := io.ReadAll(io.LimitReader(file, maxGameInfoSize+1))
	closeErr := file.Close()
	if readErr != nil {
		return readErr
	}
	if closeErr != nil {
		return closeErr
	}
	if len(data) > maxGameInfoSize {
		return fmt.Errorf("gameinfo.gi exceeds %d bytes", maxGameInfoSize)
	}

	original := string(data)
	updated, err := insertCS2MetamodSearchPath(original)
	if err != nil || updated == original {
		return err
	}
	return publishInstanceRootFile(root, name, strings.NewReader(updated), info.Mode().Perm(), info)
}

func insertCS2MetamodSearchPath(source string) (string, error) {
	var tokens []gameInfoToken
	for _, span := range gameInfoLexemes.FindAllStringIndex(source, -1) {
		raw := strings.TrimPrefix(source[span[0]:span[1]], "\ufeff")
		if strings.HasPrefix(raw, "//") || strings.HasPrefix(raw, "/*") {
			continue
		}
		tokens = append(tokens, gameInfoToken{strings.Trim(raw, `"`), span[0], raw == "{" || raw == "}"})
	}
	gameInfo := gameInfoBlock(tokens, "GameInfo")
	fileSystem := gameInfoBlock(gameInfo, "FileSystem")
	searchPaths := gameInfoBlock(fileSystem, "SearchPaths")
	if searchPaths == nil {
		return source, fmt.Errorf("SearchPaths block not found")
	}

	baseOffset := -1
	for index := 0; index+1 < len(searchPaths); index += 2 {
		key, value := searchPaths[index], searchPaths[index+1].value
		if strings.HasPrefix(key.value, "[") {
			index--
			continue
		}
		if searchPaths[index+1].brace && value == "{" {
			index = gameInfoBlockEnd(searchPaths, index+1) - 1
			continue
		}
		if !strings.EqualFold(key.value, "Game") {
			continue
		}
		if strings.EqualFold(value, metamodSearchPath) {
			return source, nil
		}
		if baseOffset < 0 && strings.EqualFold(value, "csgo") {
			baseOffset = key.offset
		}
	}
	if baseOffset < 0 {
		return source, fmt.Errorf("entry Game csgo not found in SearchPaths")
	}

	lineStart := strings.LastIndexByte(source[:baseOffset], '\n') + 1
	indent := source[lineStart:baseOffset]
	entry := "Game\t" + metamodSearchPath
	if strings.TrimSpace(indent) != "" {
		return source[:baseOffset] + entry + " " + source[baseOffset:], nil
	}
	newline := "\n"
	if strings.Contains(source, "\r\n") {
		newline = "\r\n"
	}
	return source[:lineStart] + indent + entry + newline + source[lineStart:], nil
}

func gameInfoBlock(tokens []gameInfoToken, name string) []gameInfoToken {
	for index := 0; index+1 < len(tokens); index += 2 {
		if strings.HasPrefix(tokens[index].value, "[") {
			index--
			continue
		}
		if !tokens[index+1].brace || tokens[index+1].value != "{" {
			continue
		}
		end := gameInfoBlockEnd(tokens, index+1)
		if end == len(tokens) {
			return nil
		}
		if strings.EqualFold(tokens[index].value, name) {
			return tokens[index+2 : end]
		}
		index = end - 1
	}
	return nil
}

func gameInfoBlockEnd(tokens []gameInfoToken, open int) int {
	depth := 0
	for index := open; index < len(tokens); index++ {
		if !tokens[index].brace {
			continue
		}
		switch tokens[index].value {
		case "{":
			depth++
		case "}":
			depth--
			if depth == 0 {
				return index
			}
		}
	}
	return len(tokens)
}
