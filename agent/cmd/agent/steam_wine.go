package main

import (
	"fmt"
	"os"
	"runtime"
	"strings"
)

const vRisingWineStartPrefix = `exec env WINEPREFIX="${HOME:?}/.wine-vrising" WINEDEBUG=-all WINEDLLOVERRIDES='mscoree,mshtml=' xvfb-run -a wine ./VRisingServer.exe `
const enshroudedWineStart = `exec env WINEPREFIX="${HOME:?}/.wine-enshrouded" WINEDEBUG=-all WINEDLLOVERRIDES='mscoree,mshtml=' xvfb-run -a wine ./enshrouded_server.exe`
const windroseWineStart = `cd -- {{arg:INSTANCE_DIR}} && exec xvfb-run --auto-servernum --server-args='-screen 0 1024x768x24' env WINEPREFIX="${HOME:?}/.wine" WINEARCH=win64 WINEDEBUG=-all WINE_NO_STRICT_PROT=1 wine ` + windroseExeRelativePath + ` -nullrhi -log`

func steamWineExecutable(payload map[string]any) (game, executable string) {
	if runtime.GOOS != "linux" {
		return "", ""
	}
	start := payloadValue(payload, "start_params")
	switch payloadValue(payload, "game_key") {
	case "v_rising":
		if payloadValue(payload, "steam_app_id") == "1829350" && strings.HasPrefix(start, vRisingWineStartPrefix) {
			return "V Rising", "VRisingServer.exe"
		}
	case "enshrouded":
		if payloadValue(payload, "steam_app_id") == "2278520" && start == enshroudedWineStart &&
			(payloadValue(payload, "enshrouded_wine_slots") != "" || payloadValue(payload, "wine_shared_slots") != "") {
			return "Enshrouded", "enshrouded_server.exe"
		}
	case "windrose":
		if payloadValue(payload, "steam_app_id") == "4129620" && start == windroseWineStart {
			return "Windrose", windroseExeRelativePath
		}
	}
	return "", ""
}

func withWineWindowsSteamPlatform(command string, payload map[string]any) string {
	if _, executable := steamWineExecutable(payload); executable == "" || payloadValue(payload, "wine_shared_slots") != "" ||
		strings.Contains(command, "sSteamCmdForcePlatformType") || resolveSteamAppID(nil, command) != payloadValue(payload, "steam_app_id") {
		return command
	}
	return strings.Replace(command, " +force_install_dir ", " +@sSteamCmdForcePlatformType windows +force_install_dir ", 1)
}

func verifySteamWineTools(payload map[string]any) error {
	game, executable := steamWineExecutable(payload)
	if executable == "" || payloadValue(payload, "wine_shared_slots") != "" {
		return nil
	}
	if (game == "Enshrouded" || game == "Windrose") && runtime.GOARCH != "amd64" {
		return fmt.Errorf("the %s server requires an amd64 Linux node", game)
	}
	if tool := missingWineTool(); tool != "" {
		return fmt.Errorf("the %s server requires %s on this Linux node", game, tool)
	}
	return nil
}

func verifySteamWineExecutable(instanceDir string, payload map[string]any) error {
	game, executable := steamWineExecutable(payload)
	if executable == "" {
		return nil
	}
	root, err := os.OpenRoot(instanceDir)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	info, err := root.Lstat(executable)
	if err != nil || !info.Mode().IsRegular() {
		return fmt.Errorf("the %s Windows executable is missing. Install the current server depot through the panel", game)
	}
	return nil
}
