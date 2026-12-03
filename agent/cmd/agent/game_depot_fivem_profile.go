package main

func fiveMArchiveProfile() gameDepotUpdateProfile {
	const root = "alpine/opt/cfx-server"
	executables := []string{"run.sh", root + "/ld-musl-x86_64.so.1", root + "/FXServer"}
	return gameDepotUpdateProfile{
		GameDirectory:         root + "/citizen",
		Executables:           executables,
		RequiredFiles:         []string{root + "/libcitizen-server-impl.so"},
		MutablePaths:          []string{"server.cfg", "resources", "txData", "cache", "logs"},
		UnmodifiedPaths:       append(executables, root+"/libcitizen-server-impl.so"),
		DeferRunningAutoApply: true,
		RequireStopped:        true,
	}
}
