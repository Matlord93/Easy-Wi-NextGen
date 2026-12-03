package main

import (
	"fmt"
	"os/exec"
	"runtime"
)

const (
	enshroudedWineConfig = "enshrouded_server.json"
	vRisingWineConfig    = "save-data/Settings/ServerHostSettings.json"
)

func wineSharedDepotProfile(appID string) (gameDepotUpdateProfile, bool) {
	switch appID {
	case "1829350":
		files := []string{
			"VRisingServer.exe",
			"UnityPlayer.dll",
			"GameAssembly.dll",
			"VRisingServer_Data/Plugins/x86_64/steam_api64.dll",
			"VRisingServer_Data/StreamingAssets/Settings/ServerHostSettings.json",
		}
		return gameDepotUpdateProfile{
			GameDirectory:         "VRisingServer_Data",
			RequiredFiles:         files,
			MutablePaths:          []string{"save-data", "logs"},
			GeneratedPaths:        []string{".wine-vrising"},
			UnmodifiedPaths:       files,
			DeferRunningAutoApply: true,
			RequireStopped:        true,
		}, true
	case "2278520":
		files := []string{"enshrouded_server.exe", "enshrouded_server.kfc", "enshrouded_server.kfc_resources", "steam_api64.dll", "steamwebrtc64.dll", "steam_appid.txt"}
		return gameDepotUpdateProfile{
			GameDirectory:         ".",
			RequiredFiles:         append([]string{"enshrouded_server_000.dat"}, files...),
			MutablePaths:          []string{enshroudedWineConfig, "savegame", "logs"},
			GeneratedPaths:        []string{".wine-enshrouded"},
			UnmodifiedPaths:       files,
			DeferRunningAutoApply: true,
			RequireStopped:        true,
		}, true
	default:
		return gameDepotUpdateProfile{}, false
	}
}

func wineSharedDepotRuntimeAvailable() bool {
	return runtime.GOOS == "linux" && runtime.GOARCH == "amd64" && missingWineTool() == ""
}

func missingWineTool() string {
	for _, tool := range []string{"wine", "xvfb-run", "Xvfb", "xauth"} {
		if _, err := exec.LookPath(tool); err != nil {
			return tool
		}
	}
	return ""
}

func verifyWineSharedRuntime(payload map[string]any) error {
	if payloadValue(payload, "wine_shared_slots") == "" {
		return nil
	}
	if runtime.GOOS != "linux" || runtime.GOARCH != "amd64" {
		return fmt.Errorf("shared Wine game servers require an amd64 Linux node")
	}
	if tool := missingWineTool(); tool != "" {
		return fmt.Errorf("shared Wine game servers require %s on this Linux node", tool)
	}
	return nil
}

func isManagedWineConfigPath(payload map[string]any, path string) bool {
	switch payloadValue(payload, "game_key") {
	case "enshrouded":
		return payloadValue(payload, "wine_shared_slots", "enshrouded_wine_slots") != "" && path == enshroudedWineConfig
	case "v_rising":
		return payloadValue(payload, "wine_shared_slots", "v_rising_wine_slots") != "" &&
			(path == vRisingWineConfig || path == "save-data/Settings/ServerGameSettings.json")
	default:
		return false
	}
}
