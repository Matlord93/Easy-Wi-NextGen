package main

import (
	"path/filepath"
	"strings"
)

const (
	windroseNativeExecutable = "R5/Binaries/Linux/WindroseServer-Linux-Shipping"
	windroseNativeCrashpad   = "R5/Plugins/3rdParty/Sentry/Binaries/Linux/crashpad_handler"
	windroseNativeConfig     = "R5/ServerDescription.json"
	windroseNativeSaves      = "R5/Saved"
)

func usesWindroseSharedConfig(payload map[string]any) bool {
	return payloadValue(payload, "windrose_managed_config") == "true" && payloadValue(payload, "game_key", "game_type") == "windrose"
}

func usesWindroseWineConfig(payload map[string]any) bool {
	return payloadValue(payload, "windrose_wine_managed_config") == "true" &&
		payloadValue(payload, "game_key") == "windrose" && payloadValue(payload, "steam_app_id") == "4129620" &&
		payloadValue(payload, "start_params") == windroseWineStart
}

func usesWindroseManagedConfig(payload map[string]any) bool {
	return usesWindroseSharedConfig(payload) || usesWindroseWineConfig(payload)
}

func isWindroseSharedConfigPath(payload map[string]any, path string) bool {
	return usesWindroseManagedConfig(payload) &&
		strings.TrimPrefix(filepath.ToSlash(filepath.Clean("/"+path)), "/") == windroseNativeConfig
}

func windroseSharedDepotProfile() gameDepotUpdateProfile {
	return gameDepotUpdateProfile{
		GameDirectory: "R5/Content/Paks",
		Executables:   []string{windroseNativeExecutable, windroseNativeCrashpad},
		RequiredFiles: []string{
			"Engine/Config/StagedBuild_R5.ini",
			"Engine/Binaries/ThirdParty/MsQuic/v220/linux/libmsquic.so.2",
		},
		MutablePaths:          []string{windroseNativeSaves, windroseNativeConfig},
		UnmodifiedPaths:       []string{windroseNativeExecutable, windroseNativeCrashpad},
		DeferRunningAutoApply: true,
		RequireStopped:        true,
	}
}
