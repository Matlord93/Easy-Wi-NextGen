//go:build linux

package main

import (
	"bytes"
	"crypto/rand"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"strings"

	"golang.org/x/sys/unix"
)

func ensureEnshroudedWineConfig(instanceDir string, payload map[string]any) error {
	if payloadValue(payload, "game_key") != "enshrouded" {
		return nil
	}
	shared := payloadValue(payload, "wine_shared_slots") != ""
	capacity := payloadValue(payload, "wine_shared_slots", "enshrouded_wine_slots")
	if capacity == "" {
		return nil
	}
	slots, err := strconv.Atoi(capacity)
	if err != nil || slots < 1 || slots > 16 {
		return errors.New("the Enshrouded player limit must be between 1 and 16")
	}
	port, err := enshroudedReservedPort(payload, shared)
	if err != nil {
		return err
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

	settings := make(map[string]json.RawMessage)
	original, mode, err := readEnshroudedWineConfig(dir)
	if errors.Is(err, os.ErrNotExist) {
		settings, err = initialEnshroudedWineConfig(payload)
	} else if err == nil {
		if err = json.Unmarshal(original, &settings); err != nil || settings == nil {
			return errors.New("the Enshrouded server configuration must be a JSON object")
		}
	}
	if err != nil {
		return err
	}
	for key, path := range map[string]string{"saveDirectory": "savegame", "logDirectory": "logs"} {
		if err := ensureEnshroudedDirectory(settings, key, path, shared); err != nil {
			return err
		}
	}
	settings["ip"] = json.RawMessage(`"0.0.0.0"`)
	settings["queryPort"] = json.RawMessage(strconv.Itoa(port))
	settings["slotCount"] = json.RawMessage(strconv.Itoa(slots))
	delete(settings, "gamePort") // Superseded by queryPort in current published builds.
	updated, err := json.MarshalIndent(settings, "", "  ")
	if err != nil {
		return err
	}
	updated = append(updated, '\n')
	if bytes.Equal(original, updated) && mode.Perm() == 0o600 {
		return nil
	}
	return publishInstanceRootFile(root, enshroudedWineConfig, bytes.NewReader(updated), 0o600, owner)
}

func enshroudedReservedPort(payload map[string]any, shared bool) (int, error) {
	reservations, _ := payload["port_reservations"].([]any)
	invalid := errors.New("bind Enshrouded to its reserved UDP game port")
	if shared && len(reservations) != 1 || !shared && len(reservations) != 2 {
		return 0, invalid
	}
	ports := make(map[string]int, len(reservations))
	for _, entry := range reservations {
		reservation, ok := entry.(map[string]any)
		role := payloadString(reservation["role"])
		port, err := strconv.Atoi(payloadString(reservation["port"]))
		if !ok || (role != "game" && (shared || role != "query")) || ports[role] != 0 ||
			err != nil || port < 1 || port > 65535 || payloadString(reservation["protocol"]) != "udp" {
			return 0, invalid
		}
		ports[role] = port
	}
	if ports["game"] == 0 || !shared && ports["game"] == ports["query"] {
		return 0, invalid
	}
	return ports["game"], nil
}

func readEnshroudedWineConfig(dir *os.File) ([]byte, os.FileMode, error) {
	file, err := openGameDepotOverlayChild(int(dir.Fd()), enshroudedWineConfig, unix.O_RDONLY|unix.O_NONBLOCK)
	if err != nil {
		return nil, 0, err
	}
	defer func() { _ = file.Close() }()
	info, err := file.Stat()
	if err != nil {
		return nil, 0, err
	}
	if !info.Mode().IsRegular() {
		return nil, 0, errors.New("the Enshrouded server configuration must be a regular file")
	}
	const maxConfigSize = 1 << 20
	content, err := io.ReadAll(io.LimitReader(file, maxConfigSize+1))
	if err != nil {
		return nil, 0, err
	}
	if len(content) > maxConfigSize {
		return nil, 0, errors.New("the Enshrouded server configuration exceeds the size limit")
	}
	return content, info.Mode(), nil
}

func ensureEnshroudedDirectory(settings map[string]json.RawMessage, key, directory string, shared bool) error {
	if value, ok := settings[key]; ok {
		var current string
		if err := json.Unmarshal(value, &current); err != nil {
			return fmt.Errorf("the Enshrouded %s setting must be a directory path", key)
		}
		if !shared {
			if !filepath.IsLocal(strings.ReplaceAll(current, `\`, "/")) || strings.ContainsAny(current, ":\x00") {
				return fmt.Errorf("the Enshrouded %s setting must be a relative instance path", key)
			}
			return nil
		}
		if current != directory && current != "./"+directory && current != `.\`+directory {
			return fmt.Errorf("the Enshrouded %s setting must be inside the instance at ./%s", key, directory)
		}
	}
	settings[key] = json.RawMessage(strconv.Quote("./" + directory))
	return nil
}

type enshroudedWineRole struct {
	Name                 string `json:"name"`
	Password             string `json:"password"`
	CanKickBan           bool   `json:"canKickBan"`
	CanAccessInventories bool   `json:"canAccessInventories"`
	CanEditWorld         bool   `json:"canEditWorld"`
	CanEditBase          bool   `json:"canEditBase"`
	CanExtendBase        bool   `json:"canExtendBase"`
	ReservedSlots        int    `json:"reservedSlots"`
}

func initialEnshroudedWineConfig(payload map[string]any) (map[string]json.RawMessage, error) {
	name := parseEnvVars(payload)["SERVER_NAME"]
	if name == "" {
		name = "Easy-Wi Enshrouded"
	}
	roles := []enshroudedWineRole{
		{Name: "Admin", CanKickBan: true, CanAccessInventories: true, CanEditWorld: true, CanEditBase: true, CanExtendBase: true},
		{Name: "Friend", CanAccessInventories: true, CanEditWorld: true, CanEditBase: true},
		{Name: "Guest", CanEditWorld: true},
		{Name: "Visitor"},
	}
	for i := range roles {
		roles[i].Password = rand.Text()[:16]
	}
	nameJSON, err := json.Marshal(name)
	if err != nil {
		return nil, err
	}
	rolesJSON, err := json.Marshal(roles)
	if err != nil {
		return nil, err
	}
	return map[string]json.RawMessage{
		"name": nameJSON, "userGroups": rolesJSON,
		"voiceChatMode": json.RawMessage(`"Proximity"`), "enableVoiceChat": json.RawMessage("false"),
		"enableTextChat": json.RawMessage("false"), "gameSettingsPreset": json.RawMessage(`"Default"`),
		"tags": json.RawMessage("[]"), "bans": json.RawMessage("[]"), "gameSettings": json.RawMessage("{}"),
	}, nil
}

func ensureVRisingWineConfig(instanceDir string, payload map[string]any) error {
	capacity := payloadValue(payload, "wine_shared_slots", "v_rising_wine_slots")
	if payloadValue(payload, "game_key") != "v_rising" || capacity == "" {
		return nil
	}
	slots, err := strconv.Atoi(capacity)
	if err != nil || slots < 1 || slots > 128 {
		return errors.New("the V Rising player limit must be between 1 and 128")
	}
	root, err := os.OpenRoot(instanceDir)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	if info, err := root.Lstat(vRisingWineConfig); err == nil {
		if !info.Mode().IsRegular() {
			return errors.New("the V Rising host configuration must be a regular file")
		}
		return nil // Preserve existing player limits, admin reserve, and all other settings.
	} else if !errors.Is(err, os.ErrNotExist) {
		return err
	}
	owner, err := root.Stat(".")
	if err != nil {
		return err
	}
	config := fmt.Appendf(nil, "{\n  \"MaxConnectedUsers\": %d,\n  \"MaxConnectedAdmins\": 0\n}\n", slots)
	return publishInstanceRootFile(root, vRisingWineConfig, bytes.NewReader(config), 0o600, owner)
}
