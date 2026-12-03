package main

import (
	"errors"
	"fmt"
	"strings"
)

const (
	factorioArchiveExecutable = "bin/x64/factorio"
	factorioArchiveLauncher   = "easywi-factorio-start.sh"
	factorioArchiveConfigSeed = "easywi-factorio-settings.example.json"
	terrariaArchiveExecutable = "TerrariaServer.bin.x86_64"
	terrariaArchiveLauncher   = "easywi-terraria-start.sh"
)

var errStandaloneArchiveRequiresStopped = errors.New("save and stop the server before applying the publisher archive")

func ensureStandaloneOfficialInstallStopped(service string) error {
	state, err := commandOutputRunner("systemctl", "show", "--property=ActiveState", "--", service)
	if err != nil {
		return fmt.Errorf("inspect the gameserver before applying the publisher archive: %w", err)
	}
	switch strings.TrimSpace(state) {
	case "ActiveState=inactive", "ActiveState=failed":
		return nil
	default:
		return errStandaloneArchiveRequiresStopped
	}
}

func withStandaloneOfficialStopSignal(unit, source string) string {
	if source == "factorio" {
		return strings.Replace(unit, "Restart=on-failure\n", gameDepotStopDirectives+"Restart=on-failure\n", 1)
	}
	return unit
}

func validateStandaloneOfficialArchiveTarget(payload map[string]any) error {
	if payloadValue(payload, "target_build_id", "target_version", "locked_build_id", "locked_version") != "" {
		return errors.New("this standalone publisher archive only supports the current stable release")
	}
	return nil
}

func officialArchiveProfile(source string) (gameDepotUpdateProfile, bool) {
	switch source {
	case "factorio":
		return gameDepotUpdateProfile{
			GameDirectory:         "data",
			Executables:           []string{factorioArchiveExecutable, factorioArchiveLauncher},
			RequiredFiles:         []string{"config-path.cfg", "data/base/info.json", "data/core/info.json", factorioArchiveConfigSeed},
			MutablePaths:          []string{"config", "mods", "saves", "server-settings.json"},
			UnmodifiedPaths:       []string{factorioArchiveExecutable, factorioArchiveLauncher, factorioArchiveConfigSeed, "config-path.cfg"},
			DeferRunningAutoApply: true,
			RequireStopped:        true,
		}, true
	case "terraria":
		return gameDepotUpdateProfile{
			GameDirectory:         "lib64",
			Executables:           []string{terrariaArchiveExecutable, terrariaArchiveLauncher},
			RequiredFiles:         []string{"TerrariaServer.exe", "lib64/libSDL3.so.0"},
			MutablePaths:          []string{"worlds", "serverconfig.txt", "banlist.txt"},
			UnmodifiedPaths:       []string{terrariaArchiveExecutable, terrariaArchiveLauncher, "TerrariaServer.exe", "lib64/libSDL3.so.0"},
			DeferRunningAutoApply: true,
			RequireStopped:        true,
		}, true
	default:
		return gameDepotUpdateProfile{}, false
	}
}

const factorioArchiveStart = `#!/bin/bash
set -eu
umask 027
port=$1
slots=$2
mkdir -p -- saves
if [[ ! -e server-settings.json && ! -L server-settings.json ]]; then
    if [[ ! "$slots" =~ ^[1-9][0-9]*$ ]]; then
        printf 'Invalid number of Factorio player slots.\n' >&2
        exit 1
    fi
    initial_config=$(mktemp -- .easywi-settings.XXXXXX)
    trap 'rm -f -- "$initial_config"' EXIT
    sed "s/\"max_players\":0/\"max_players\":$slots/" easywi-factorio-settings.example.json > "$initial_config"
    ln -- "$initial_config" server-settings.json
    rm -- "$initial_config"
    trap - EXIT
fi
if ! compgen -G 'saves/*.zip' > /dev/null; then
    initial_save=$(mktemp -d -- saves/.easywi-world.XXXXXX)
    trap 'rm -rf -- "$initial_save"' EXIT
    if [[ -f save.zip && ! -L save.zip ]]; then
        cp -- save.zip "$initial_save/easywi.zip"
    else
        ./bin/x64/factorio --create "$initial_save/easywi.zip"
    fi
    ln -- "$initial_save/easywi.zip" saves/easywi.zip
    rm -rf -- "$initial_save"
    trap - EXIT
fi
exec ./bin/x64/factorio --start-server-load-latest --server-settings server-settings.json --port "$port"
`

const terrariaArchiveStart = `#!/bin/bash
set -eu
umask 027
port=$1
slots=$2
mkdir -p -- worlds
if [[ ! -e serverconfig.txt && ! -L serverconfig.txt ]]; then
    (set -o noclobber; printf 'world=worlds/EasyWiWorld.wld\nworldname=EasyWiWorld\nautocreate=1\nmaxplayers=%d\nport=%d\nupnp=0\n' "$slots" "$port" > serverconfig.txt)
fi
export MONO_IOMAP=all
exec ./TerrariaServer.bin.x86_64 -config serverconfig.txt -port "$port" -noupnp
`
