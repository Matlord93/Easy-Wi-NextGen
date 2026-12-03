package main

func squadSharedDepotProfile() gameDepotUpdateProfile {
	const (
		launcher    = "SquadGameServer.sh"
		binary      = "SquadGame/Binaries/Linux/SquadGameServer"
		steamClient = "SquadGame/Binaries/Linux/steamclient.so"
		eosSDK      = "SquadGame/Binaries/Linux/libEOSSDK-Linux-Shipping.so"
		gamePak     = "SquadGame/Content/Paks/pakchunk0-LinuxServer.pak"
	)
	return gameDepotUpdateProfile{
		GameDirectory: "SquadGame",
		Executables:   []string{launcher, binary},
		RequiredFiles: []string{
			steamClient, eosSDK, gamePak, "SquadGame/ServerConfig/Server.cfg",
		},
		MutablePaths: []string{
			"SquadGame/ServerConfig", "SquadGame/Saved", "SquadGame/Plugins/Mods", "steamapps/workshop",
		},
		UnmodifiedPaths:       []string{launcher, binary, steamClient, eosSDK, gamePak},
		DeferRunningAutoApply: true,
		RequireStopped:        true,
	}
}
