package main

func licensedBohemiaDepotProfile(source string) (gameDepotUpdateProfile, bool) {
	const battleye = "battleye/beserver_x64.so"
	switch source {
	case "dayz":
		return gameDepotUpdateProfile{
			GameDirectory: "addons",
			Executables:   []string{"DayZServer"},
			RequiredFiles: []string{
				"libsteam_api.so", "steamclient.so", battleye, "addons/worlds_chernarusplus.pbo", "serverDZ.cfg",
			},
			MutablePaths:          []string{"serverDZ.cfg", "profiles", "mpmissions", "mods", "keys", "battleye", "steamapps/workshop"},
			UnmodifiedPaths:       []string{"DayZServer", "libsteam_api.so", "steamclient.so", battleye},
			ImportForbiddenPaths: []string{
				"profiles", "mods", "steamapps/workshop", "priority.txt", "whitelist.txt",
				"battleye/beserver_x64.cfg", "battleye/bans.txt",
			},
			DeferRunningAutoApply: true,
			RequireStopped:        true,
		}, true
	case "arma3":
		return gameDepotUpdateProfile{
			GameDirectory: "addons",
			Executables:   []string{"arma3server_x64"},
			RequiredFiles: []string{
				"linux64/libsteam_api.so", "linux64/steamclient.so", battleye, "dta/bin.pbo", "dta/core.pbo", "addons/a3.pbo",
			},
			MutablePaths: []string{
				"server.cfg", "basic.cfg", ".local/share/Arma 3", ".local/share/Arma 3 - Other Profiles",
				"mpmissions", "mods", "keys", "battleye", "steamapps/workshop",
			},
			UnmodifiedPaths:       []string{"arma3server_x64", "linux64/libsteam_api.so", "linux64/steamclient.so", battleye},
			ImportForbiddenPaths: []string{
				"server.cfg", "basic.cfg", ".local/share/Arma 3", ".local/share/Arma 3 - Other Profiles",
				"mods", "steamapps/workshop", "battleye/beserver_x64.cfg", "battleye/bans.txt",
			},
			DeferRunningAutoApply: true,
			RequireStopped:        true,
		}, true
	default:
		return gameDepotUpdateProfile{}, false
	}
}
