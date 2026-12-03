package main

import (
	"os/exec"
	"runtime"
)

func hytaleSharedDepotProfile() gameDepotUpdateProfile {
	return gameDepotUpdateProfile{
		GameDirectory: "Server",
		RequiredFiles: []string{"Server/HytaleServer.jar", "Assets.zip"},
		MutablePaths: []string{
			"Server/universe", "Server/mods", "Server/backups", "Server/logs",
			"Server/config.json", "Server/permissions.json", "Server/bans.json", "Server/whitelist.json",
			"Server/auth.enc", "Server/auth.key",
		},
		UnmodifiedPaths:       []string{"Server/HytaleServer.jar", "Server/HytaleServer.aot", "Assets.zip"},
		DeferRunningAutoApply: true,
		RequireStopped:        true,
	}
}

func hytaleSharedDepotRuntimeAvailable() bool {
	if runtime.GOOS != "linux" {
		return false
	}
	for _, name := range []string{"java25", "java"} {
		path, err := exec.LookPath(name)
		if err == nil && validateManagedJava(path, 25) == nil {
			return true
		}
	}
	return false
}
