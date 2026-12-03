package main

import (
	"context"
	"log"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"easywi/agent/internal/api"
	"easywi/agent/internal/jobs"
)

var depotBuildIDPattern = regexp.MustCompile(`^[1-9][0-9]{0,19}$`)

const (
	arkLinuxExecutable           = "ShooterGame/Binaries/Linux/ShooterGameServer"
	palworldSteamClient          = "linux64/steamclient.so"
	palworldSteamClientFallback  = ".steam/sdk64/steamclient.so"
	palworldGeneratedSteamClient = "Pal/Binaries/Linux/steamclient.so"
	satisfactoryLinuxLauncher    = "FactoryServer.sh"
	satisfactoryLinuxExecutable  = "Engine/Binaries/Linux/FactoryServer-Linux-Shipping"
	valheimLinuxExecutable       = "valheim_server.x86_64"
)

type gameDepotRecipe struct {
	AppID          string
	Source         string `json:",omitempty"`
	Platforms      []string
	RequireReflink bool
}

func (recipe gameDepotRecipe) identity() string {
	if recipe.Source != "" {
		return recipe.Source
	}
	return recipe.AppID
}

func (recipe gameDepotRecipe) profile() (gameDepotUpdateProfile, bool) {
	switch recipe.Source {
	case "":
		return gameDepotProfile(recipe.AppID)
	case "factorio", "terraria":
		return officialArchiveProfile(recipe.Source)
	case "fivem":
		return fiveMArchiveProfile(), true
	case "dayz", "arma3":
		return licensedBohemiaDepotProfile(recipe.Source)
	case "windrose":
		return windroseSharedDepotProfile(), true
	case "hytale":
		return hytaleSharedDepotProfile(), true
	default:
		return gameDepotUpdateProfile{}, false
	}
}

type officialGameArchive struct {
	ID       string
	Version  string
	URL      string
	Checksum string
}

type gameDepotUpdateProfile struct {
	GameDirectory         string
	Executables           []string
	RequiredFiles         []string
	MutablePaths          []string
	GeneratedPaths        []string
	UnmodifiedPaths       []string
	DeferRunningAutoApply bool
	RequireStopped        bool
	MergeSevenDaysConfig  bool
	ImportForbiddenPaths  []string
	CS2                   bool
}

func gameDepotProfile(appID string) (gameDepotUpdateProfile, bool) {
	var gameDirectory string
	switch appID {
	case "730":
		return gameDepotUpdateProfile{
			GameDirectory: "game/csgo",
			Executables:   []string{"game/cs2.sh", "game/bin/linuxsteamrt64/cs2"},
			CS2:           true,
		}, true
	case "740":
		gameDirectory = "csgo"
	case "4020":
		gameDirectory = "garrysmod"
	case "232250":
		gameDirectory = "tf"
	case "232330":
		gameDirectory = "cstrike"
	case "232370":
		gameDirectory = "hl2mp"
	case "222860":
		gameDirectory = "left4dead2"
	case "222840":
		gameDirectory = "left4dead"
	case "232290":
		gameDirectory = "dod"
	case "258550":
		return gameDepotUpdateProfile{
			GameDirectory: "RustDedicated_Data",
			Executables:   []string{"RustDedicated"},
			MutablePaths:  []string{"server", "cfg", "maps", "oxide", "carbon", "HarmonyMods"},
			// Oxide replaces these shipped assemblies. Their local patches
			// must be updated for the matching Rust build before activation.
			UnmodifiedPaths: []string{
				"RustDedicated_Data/Managed/Assembly-CSharp.dll",
				"RustDedicated_Data/Managed/Facepunch.Console.dll",
				"RustDedicated_Data/Managed/Facepunch.Network.dll",
				"RustDedicated_Data/Managed/Facepunch.Rcon.dll",
				"RustDedicated_Data/Managed/Facepunch.Sqlite.dll",
				"RustDedicated_Data/Managed/Facepunch.UnityEngine.dll",
				"RustDedicated_Data/Managed/Rust.Clans.Local.dll",
				"RustDedicated",
			},
		}, true
	case "2394010":
		return gameDepotUpdateProfile{
			GameDirectory:         "Pal",
			Executables:           []string{"PalServer.sh", "Pal/Binaries/Linux/PalServer-Linux-Shipping"},
			MutablePaths:          []string{"Pal/Saved"},
			GeneratedPaths:        []string{palworldGeneratedSteamClient},
			DeferRunningAutoApply: true,
			RequireStopped:        true,
			UnmodifiedPaths: []string{
				"PalServer.sh",
				"Pal/Binaries/Linux/PalServer-Linux-Shipping",
				palworldSteamClient,
			},
		}, true
	case "1690800":
		return gameDepotUpdateProfile{
			GameDirectory:         "FactoryGame",
			Executables:           []string{satisfactoryLinuxLauncher, satisfactoryLinuxExecutable},
			MutablePaths:          []string{".config/Epic/FactoryGame/Saved", "FactoryGame/Saved", "FactoryGame/Mods"},
			DeferRunningAutoApply: true,
			UnmodifiedPaths: []string{
				satisfactoryLinuxLauncher,
				satisfactoryLinuxExecutable,
			},
		}, true
	case "896660":
		return gameDepotUpdateProfile{
			GameDirectory: "valheim_server_Data",
			Executables:   []string{valheimLinuxExecutable},
			RequiredFiles: []string{"UnityPlayer.so", "docker/steamclient.so"},
			MutablePaths:  []string{".config/unity3d/IronGate/Valheim", "BepInEx", "start_server.sh"},
			UnmodifiedPaths: []string{
				valheimLinuxExecutable,
				"UnityPlayer.so",
				"valheim_server_Data/Managed/assembly_valheim.dll",
			},
		}, true
	case "380870":
		return gameDepotUpdateProfile{
			GameDirectory:         "jre64",
			Executables:           []string{"start-server.sh", "ProjectZomboid64", "jre64/bin/java"},
			RequiredFiles:         []string{"ProjectZomboid64.json", "jre64/lib/server/libjvm.so"},
			MutablePaths:          []string{"Zomboid", "steamapps/workshop", "mods"},
			DeferRunningAutoApply: true,
			RequireStopped:        true,
			UnmodifiedPaths: []string{
				"start-server.sh",
				"ProjectZomboid64",
				"ProjectZomboid64.json",
				"jre64/bin/java",
				"jre64/lib/server/libjvm.so",
			},
		}, true
	case "376030":
		return gameDepotUpdateProfile{
			GameDirectory:         "ShooterGame",
			Executables:           []string{arkLinuxExecutable},
			RequiredFiles:         []string{"ShooterGame/Binaries/Linux/libsteam_api.so", "ShooterGame/Binaries/Linux/libEOSSDK-Linux-Shipping.so", "ShooterGame/Binaries/Linux/steamclient.so"},
			MutablePaths:          []string{"ShooterGame/Saved", "ShooterGame/Content/Mods", "steamapps/workshop"},
			DeferRunningAutoApply: true,
			RequireStopped:        true,
			UnmodifiedPaths: []string{
				arkLinuxExecutable,
				"ShooterGame/Binaries/Linux/libsteam_api.so",
				"ShooterGame/Binaries/Linux/libEOSSDK-Linux-Shipping.so",
				"ShooterGame/Binaries/Linux/steamclient.so",
			},
		}, true
	case "294420":
		return gameDepotUpdateProfile{
			GameDirectory:         "7DaysToDieServer_Data",
			Executables:           []string{"startserver.sh", "7DaysToDieServer.x86_64"},
			RequiredFiles:         []string{sevenDaysConfig, "UnityPlayer.so"},
			MutablePaths:          []string{".local/share/7DaysToDie", "Mods"},
			DeferRunningAutoApply: true,
			RequireStopped:        true,
			MergeSevenDaysConfig:  true,
			UnmodifiedPaths: []string{
				"startserver.sh",
				"7DaysToDieServer.x86_64",
				"UnityPlayer.so",
				"7DaysToDieServer_Data/Managed/Assembly-CSharp.dll",
				"Mods/0_TFP_Harmony/0Harmony.dll",
			},
		}, true
	case "403240":
		return squadSharedDepotProfile(), true
	case "443030":
		return conanEnhancedDepotProfile(), true
	case "1829350", "2278520":
		return wineSharedDepotProfile(appID)
	default:
		return gameDepotUpdateProfile{}, false
	}
	return gameDepotUpdateProfile{GameDirectory: gameDirectory, Executables: []string{"srcds_run"}}, true
}

func (recipe gameDepotRecipe) sharedUpdateProfile() (gameDepotUpdateProfile, bool) {
	if recipe.Source != "" && recipe.AppID != "" {
		return gameDepotUpdateProfile{}, false
	}
	profile, supported := recipe.profile()
	if !supported || !recipe.RequireReflink {
		return gameDepotUpdateProfile{}, false
	}
	if recipe.AppID == "222860" {
		return profile, slices.Equal(recipe.Platforms, []string{"windows", "linux"})
	}
	if isWineSharedDepotApp(recipe.AppID) {
		return profile, slices.Equal(recipe.Platforms, []string{"windows"})
	}
	return profile, slices.Equal(recipe.Platforms, []string{"linux"})
}

func isWineSharedDepotApp(appID string) bool {
	return appID == "1829350" || appID == "2278520"
}

func isRegisteredGameDepot(source string) bool {
	switch source {
	case "dayz", "arma3", "hytale", "windrose":
		return true
	default:
		return false
	}
}

func (recipe gameDepotRecipe) matches(other gameDepotRecipe) bool {
	return recipe.AppID == other.AppID && recipe.Source == other.Source && recipe.RequireReflink == other.RequireReflink &&
		slices.Equal(recipe.Platforms, other.Platforms)
}

type gameDepotCacheResult struct {
	buildID string
	mode    string
	reused  bool
}

func gameDepotRequiresReflink(payload map[string]any) bool {
	raw, _ := payload["game_depot_cache"].(map[string]any)
	required, _ := raw["require_reflink"].(bool)
	return required
}

func readGameDepotRecipe(payload map[string]any) (gameDepotRecipe, bool) {
	if payloadValue(payload, "minecraft_managed") == "true" || payloadValue(payload, "target_build_id", "target_version") != "" {
		return gameDepotRecipe{}, false
	}
	if gameType, _ := resolveGameType(payload); strings.Contains(gameType, "minecraft") {
		return gameDepotRecipe{}, false
	}
	raw, ok := payload["game_depot_cache"].(map[string]any)
	if !ok {
		return gameDepotRecipe{}, false
	}
	var platforms []string
	switch values := raw["platforms"].(type) {
	case []any:
		if len(values) < 1 || len(values) > 2 {
			return gameDepotRecipe{}, false
		}
		for _, v := range values {
			platform, ok := v.(string)
			if !ok {
				return gameDepotRecipe{}, false
			}
			platforms = append(platforms, platform)
		}
	case []string:
		platforms = values
	}
	required, _ := raw["require_reflink"].(bool)
	if rawSource, isArchive := raw["source"]; isArchive {
		source, ok := rawSource.(string)
		recipe := gameDepotRecipe{Source: source, Platforms: platforms, RequireReflink: required}
		_, hasSteamApp := raw["steam_app_id"]
		if !ok || source == "" || hasSteamApp || len(raw) != 3 || source != payloadValue(payload, "game_key") {
			return gameDepotRecipe{}, false
		}
		_, supported := recipe.sharedUpdateProfile()
		return recipe, supported
	}
	appID, ok := raw["steam_app_id"].(string)
	if !ok || !depotBuildIDPattern.MatchString(appID) || appID != payloadValue(payload, "steam_app_id") {
		return gameDepotRecipe{}, false
	}
	if _, err := strconv.ParseUint(appID, 10, 32); err != nil {
		return gameDepotRecipe{}, false
	}
	if isWineSharedDepotApp(appID) {
		recipe := gameDepotRecipe{AppID: appID, Platforms: platforms, RequireReflink: required}
		_, supported := recipe.sharedUpdateProfile()
		return recipe, supported
	}
	if len(platforms) == 1 && platforms[0] == "linux" ||
		appID == "222860" && len(platforms) == 2 && platforms[0] == "windows" && platforms[1] == "linux" {
		recipe := gameDepotRecipe{AppID: appID, Platforms: platforms, RequireReflink: required}
		if required {
			_, supported := recipe.sharedUpdateProfile()
			return recipe, supported
		}
		return recipe, true
	}
	return gameDepotRecipe{}, false
}

func (result gameDepotCacheResult) apply(output map[string]string) {
	if result.buildID != "" {
		output["build_id"] = result.buildID
		output["game_depot_mode"] = result.mode
		output["game_depot_reused"] = strconv.FormatBool(result.reused)
	}
}

func renewGameDepotJobLease(ctx context.Context, client *api.Client, job jobs.Job) func() {
	_, usesDepot := readGameDepotRecipe(job.Payload)
	archiveSource, _ := readStandaloneOfficialArchive(job.Payload)
	usesArchive := archiveSource != "" && job.Type != "instance.start"
	if !usesDepot && !usesArchive && job.Type != "instance.restart" {
		return func() {}
	}
	ctx, cancel := context.WithCancel(ctx)
	done := make(chan struct{})
	go func() {
		defer close(done)
		ticker := time.NewTicker(2 * time.Minute)
		defer ticker.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-ticker.C:
				touchCtx, stop := context.WithTimeout(ctx, 10*time.Second)
				err := client.SubmitJobLogs(touchCtx, job.ID, []string{}, nil)
				stop()
				if err != nil && ctx.Err() == nil {
					log.Printf("renew gameserver job lease job=%s: %v", job.ID, err)
				}
			}
		}
	}()
	return func() {
		cancel()
		<-done
	}
}
