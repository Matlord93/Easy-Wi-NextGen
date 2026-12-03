//go:build linux

package main

import (
	"errors"
	"fmt"
	"io"
	"os"
	"strconv"
	"strings"

	"golang.org/x/sys/unix"
)

const fiveMConfigName = "server.cfg"

func ensureFiveMConfig(instanceDir string, payload map[string]any) error {
	if payloadValue(payload, "five_m_managed_config") != "true" || payloadValue(payload, "game_key", "game_type") != "fivem" {
		return nil
	}
	reservations := make(map[string]string)
	applyPortReservations(reservations, payload)
	port, err := strconv.Atoi(reservations["PORT_GAME_UDP"])
	if err != nil || port < 1 || port > 65535 || reservations["PORT_GAME_TCP"] != strconv.Itoa(port) {
		return errors.New("bind FiveM to the same reserved game port for UDP and TCP")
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
	current, err := readFiveMInstanceConfig(dir)
	if errors.Is(err, os.ErrNotExist) {
		slots, _ := strconv.Atoi(parseEnvVars(payload)["MAX_PLAYERS"])
		if slots < 1 {
			slots = 16
		}
		current = fmt.Sprintf("sv_hostname \"Easy-Wi FiveM\"\nsv_maxclients %d\nset sv_licenseKey \"\"\n", slots)
	} else if err != nil {
		return err
	}
	updated := configureFiveMEndpoints(current, port)
	if updated == current {
		return nil
	}
	return publishInstanceRootFile(root, fiveMConfigName, strings.NewReader(updated), 0o600, owner)
}

func readFiveMInstanceConfig(dir *os.File) (string, error) {
	file, err := openGameDepotOverlayChild(int(dir.Fd()), fiveMConfigName, unix.O_RDONLY)
	if err != nil {
		return "", err
	}
	defer func() { _ = file.Close() }()
	info, err := file.Stat()
	if err != nil {
		return "", err
	}
	if !info.Mode().IsRegular() {
		return "", errors.New("the FiveM server.cfg must be a regular file")
	}
	const maxConfigSize = 1 << 20
	content, err := io.ReadAll(io.LimitReader(file, maxConfigSize+1))
	if err != nil {
		return "", err
	}
	if len(content) > maxConfigSize {
		return "", errors.New("the FiveM server.cfg exceeds the size limit")
	}
	return string(content), nil
}

func configureFiveMEndpoints(config string, port int) string {
	newline := "\n"
	if strings.Contains(config, "\r\n") {
		newline = "\r\n"
	}
	var result strings.Builder
	fmt.Fprintf(&result, "endpoint_add_tcp \"0.0.0.0:%d\"%sendpoint_add_udp \"0.0.0.0:%d\"%s", port, newline, port, newline)
	for line := range strings.SplitAfterSeq(config, "\n") {
		command, _, _ := strings.Cut(strings.TrimSpace(line), " ")
		command, _, _ = strings.Cut(command, "\t")
		if !strings.EqualFold(command, "endpoint_add_tcp") && !strings.EqualFold(command, "endpoint_add_udp") {
			result.WriteString(line)
		}
	}
	return result.String()
}
