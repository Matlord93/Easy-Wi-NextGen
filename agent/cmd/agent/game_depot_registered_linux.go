//go:build linux

package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io/fs"
	"os"
	"os/signal"
	"path/filepath"
	"runtime"
	"strings"
	"syscall"
	"time"

	"golang.org/x/sys/unix"
)

const registeredGameDepotIndex = "import.json"

func runGameDepotCLI(args []string) error {
	if len(args) == 0 || args[0] != "register" {
		return errors.New("usage: easywi-agent game-depot register --game GAME --build-id BUILD --pool DIRECTORY --source DIRECTORY")
	}
	options := flag.NewFlagSet("game-depot register", flag.ContinueOnError)
	game := options.String("game", "", "dayz, arma3, windrose or hytale")
	build := options.String("build-id", "", "positive upstream or operator release number")
	pool := options.String("pool", "", "agent gameserver storage pool")
	source := options.String("source", "", "fresh publisher server files in a root-owned directory")
	if err := options.Parse(args[1:]); err != nil {
		if errors.Is(err, flag.ErrHelp) {
			return nil
		}
		return err
	}
	if options.NArg() != 0 || !isRegisteredGameDepot(*game) || !depotBuildIDPattern.MatchString(*build) {
		return errors.New("select a supported game and a positive numeric build identifier")
	}
	if os.Geteuid() != 0 || runtime.GOARCH != "amd64" {
		return errors.New("register game depots as root on a Linux amd64 agent")
	}
	if err := checkRegisteredDepotPath(*pool); err != nil {
		return fmt.Errorf("gameserver storage pool: %w", err)
	}
	if err := checkRegisteredDepotPath(*source); err != nil {
		return fmt.Errorf("publisher staging directory: %w", err)
	}
	if !probeSharedGameDepot(*pool) {
		return errors.New("the gameserver storage pool requires reflinks and atomic build exchanges")
	}
	cache, err := openGameDepotPool(*pool)
	if err != nil {
		return err
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	recipe := gameDepotRecipe{Source: *game, Platforms: []string{"linux"}, RequireReflink: true}
	if err := registerGameDepot(ctx, cache, recipe, *build, *source); err != nil {
		return err
	}
	fmt.Printf("Registered %s build %s for %s. The agent will announce it with its next heartbeat.\n", *game, *build, *pool)
	return nil
}

// Keep the administrator's import outside directories another account can
// rename. A root-owned sticky ancestor such as /tmp protects its owned child.
func checkRegisteredDepotPath(path string) error {
	if !filepath.IsAbs(path) || filepath.Clean(path) != path || path == "/" {
		return errors.New("expected a clean absolute directory other than the filesystem root")
	}
	for current := path; ; current = filepath.Dir(current) {
		info, err := os.Lstat(current)
		if err != nil {
			return err
		}
		stat, owned := info.Sys().(*syscall.Stat_t)
		stickyAncestor := owned && stat.Uid == 0 && current != path && info.Mode()&os.ModeSticky != 0
		if !info.IsDir() || !owned || (stat.Uid != 0 && stat.Uid != uint32(os.Geteuid())) ||
			(info.Mode().Perm()&0o022 != 0 && !stickyAncestor) {
			return fmt.Errorf("directory %q must be owned and protected by the administrator", current)
		}
		if current == "/" {
			return nil
		}
	}
}

func readRegisteredDepotIndex(recipeDir string) (gameDepotIndex, error) {
	var index gameDepotIndex
	data, info, err := readGameSwitchFile(filepath.Join(recipeDir, registeredGameDepotIndex), 4096)
	if err != nil {
		return index, err
	}
	owner, _ := fileOwnerIDs(info)
	if owner != os.Geteuid() || info.Mode().Perm() != 0o600 ||
		json.Unmarshal(data, &index) != nil || !depotBuildIDPattern.MatchString(index.BuildID) {
		return index, errors.New("invalid administrator build registration")
	}
	return index, nil
}

// The CLI checks the ancestor permissions of cache and source before importing.
func registerGameDepot(ctx context.Context, cache string, recipe gameDepotRecipe, build, source string) error {
	profile, supported := recipe.sharedUpdateProfile()
	if !supported || !isRegisteredGameDepot(recipe.Source) || !depotBuildIDPattern.MatchString(build) {
		return errors.New("invalid game depot registration")
	}
	recipeDir := gameDepotRecipeDirectory(cache, recipe)
	if err := ensureGameDepotDirectory(recipeDir, 0o700); err != nil {
		return err
	}
	unlock, err := lockGameDepot(ctx, filepath.Join(recipeDir, "build.lock"))
	if err != nil {
		return err
	}
	defer unlock()

	current, err := readRegisteredDepotIndex(recipeDir)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	if len(build) < len(current.BuildID) || (len(build) == len(current.BuildID) && build < current.BuildID) {
		return fmt.Errorf("build %s is older than registered build %s", build, current.BuildID)
	}
	tree := filepath.Join(recipeDir, build)
	if _, err := os.Lstat(tree); errors.Is(err, os.ErrNotExist) {
		if err := publishRegisteredDepot(ctx, recipeDir, recipe, profile, build, source, tree); err != nil {
			return err
		}
	} else if err != nil {
		return err
	}
	if err := verifyGameDepot(tree, recipe, build); err != nil {
		return fmt.Errorf("registered build %s: %w", build, err)
	}
	index, err := json.Marshal(gameDepotIndex{BuildID: build, CheckedAt: time.Now().UTC()})
	if err != nil {
		return err
	}
	return writeDurableGameDepotFile(filepath.Join(recipeDir, registeredGameDepotIndex), index)
}

func publishRegisteredDepot(ctx context.Context, recipeDir string, recipe gameDepotRecipe, profile gameDepotUpdateProfile, build, source, tree string) error {
	if err := verifyFreshDepotInput(ctx, source, profile, recipe.Source); err != nil {
		return err
	}
	stage, err := os.MkdirTemp(recipeDir, ".register-")
	if err != nil {
		return err
	}
	defer func() { _ = os.RemoveAll(stage) }()
	if _, err := cloneGameBuild(ctx, source, stage); err != nil {
		return fmt.Errorf("seal the publisher build: %w", err)
	}
	if err := verifyFreshDepotInput(ctx, stage, profile, recipe.Source); err != nil {
		return fmt.Errorf("verify sealed publisher build: %w", err)
	}
	if err := os.WriteFile(filepath.Join(stage, officialArchiveBuildMarker), []byte(build), 0o600); err != nil {
		return err
	}
	if err := verifyGameDepot(stage, recipe, build); err != nil {
		return err
	}
	directory, err := os.Open(recipeDir)
	if err != nil {
		return err
	}
	defer func() { _ = directory.Close() }()
	// Flush file data and metadata before making this build available to
	// any instance. A directory fsync alone does not seal cloned files.
	if err := unix.Syncfs(int(directory.Fd())); err != nil {
		return fmt.Errorf("persist publisher build data: %w", err)
	}
	if err := ctx.Err(); err != nil {
		return err
	}
	if err := os.Rename(stage, tree); err != nil {
		return err
	}
	return directory.Sync()
}

func verifyFreshDepotInput(ctx context.Context, path string, profile gameDepotUpdateProfile, source string) error {
	root, err := os.OpenRoot(path)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	if err := fs.WalkDir(root.FS(), ".", func(name string, entry fs.DirEntry, walkErr error) error {
		if walkErr != nil {
			return walkErr
		}
		if err := ctx.Err(); err != nil {
			return err
		}
		if privateDepotImportName(strings.ToLower(entry.Name())) {
			return fmt.Errorf("private Steam, authentication or instance file is present at %q", name)
		}
		info, err := entry.Info()
		if err != nil {
			return err
		}
		owner, _ := fileOwnerIDs(info)
		if owner != os.Geteuid() || info.Mode().Perm()&0o022 != 0 || (!info.IsDir() && !info.Mode().IsRegular()) {
			return fmt.Errorf("only administrator-owned files and directories without other writers can be imported: %q", name)
		}
		if stat, ok := info.Sys().(*syscall.Stat_t); info.Mode().IsRegular() && (!ok || stat.Nlink != 1) {
			return fmt.Errorf("remove hard links from the publisher snapshot before importing %q", name)
		}
		return nil
	}); err != nil {
		return err
	}
	for _, private := range profile.ImportForbiddenPaths {
		if _, err := root.Lstat(private); !errors.Is(err, os.ErrNotExist) {
			return fmt.Errorf("import only a fresh distribution without private data at %q", private)
		}
	}
	switch source {
	case "hytale":
		return verifyHytaleDepotImport(root)
	case "dayz", "arma3":
		return verifyBohemiaSharedDepot(root, source)
	default:
		return nil
	}
}

func privateDepotImportName(name string) bool {
	switch name {
	case officialArchiveBuildMarker, ".steam", ".steamcmd", ".easywi-credentials", ".hytale-downloader-credentials.json", "loginusers.vdf", "config.vdf":
		return true
	default:
		return strings.HasPrefix(name, "ssfn") || strings.Contains(name, "credentials")
	}
}

func resolveRegisteredGameDepot(recipeDir string, recipe gameDepotRecipe) (gameDepotBuild, error) {
	index, err := readRegisteredDepotIndex(recipeDir)
	if err != nil {
		return gameDepotBuild{}, fmt.Errorf("register a publisher build for this game and storage pool: %w", err)
	}
	tree := filepath.Join(recipeDir, index.BuildID)
	if err := verifyGameDepot(tree, recipe, index.BuildID); err != nil {
		return gameDepotBuild{}, err
	}
	index.CheckedAt = time.Now().UTC()
	if err := writeGameDepotIndex(filepath.Join(recipeDir, "public.json"), index); err != nil {
		return gameDepotBuild{}, err
	}
	return gameDepotBuild{id: index.BuildID, tree: tree, reused: true}, nil
}

func registeredGameDepotsForPool(pool string) []string {
	cache, err := findGameDepotPool(pool)
	if err != nil {
		return nil
	}
	var games []string
	for _, game := range []string{"dayz", "arma3", "hytale", "windrose"} {
		recipe := gameDepotRecipe{Source: game, Platforms: []string{"linux"}, RequireReflink: true}
		recipeDir := gameDepotRecipeDirectory(cache, recipe)
		if verifyGameDepotDirectory(recipeDir, 0o700) != nil {
			continue
		}
		index, err := readRegisteredDepotIndex(recipeDir)
		if err != nil || verifyGameDepot(filepath.Join(recipeDir, index.BuildID), recipe, index.BuildID) != nil {
			continue
		}
		if (game == "hytale" && !hytaleSharedDepotRuntimeAvailable()) || (game == "windrose" && !windroseSharedDepotRuntimeAvailable()) {
			continue
		}
		games = append(games, game)
	}
	return games
}
