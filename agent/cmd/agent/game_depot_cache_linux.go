//go:build linux

package main

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"sync"
	"syscall"
	"time"

	"easywi/agent/internal/jobs"
	"golang.org/x/sys/unix"
)

const (
	gameDepotCacheAccount = "easywi-depot-cache"
	gameDepotCacheName    = ".easywi-game-builds"
	gameDepotRefresh      = 10 * time.Minute
)

var gameDepotAccountLock sync.Mutex

// A lookup is independent of the customer and includes the artifact recipe.
// A refresh can change this pointer but never alters an already published build.
type gameDepotIndex struct {
	BuildID   string    `json:"build_id"`
	CheckedAt time.Time `json:"checked_at"`
}

type gameDepotBuild struct {
	id     string
	tree   string
	reused bool
}

func gameDepotCacheSupported() bool {
	if os.Geteuid() != 0 || (runtime.GOARCH != "amd64" && runtime.GOARCH != "386") {
		return false
	}
	for _, tool := range []string{"runuser", "getent", "id", "groupadd", "useradd", "stdbuf", "tar"} {
		if !commandExists(tool) {
			return false
		}
	}
	return commandExists("curl") || commandExists("wget")
}

func advertiseGameDepotReflink(pool string) bool {
	if !probeSharedGameDepot(pool) {
		return false
	}
	_, _, err := gameDepotBuilderIDs()
	return err == nil && gameDepotBuilderCanTraverse(pool)
}

func gameDepotBuilderCanTraverse(path string) bool {
	return exec.Command("runuser", "-u", gameDepotCacheAccount, "--", "/bin/sh", "-c", `test -x "$1"`, "easywi-depot", path).Run() == nil
}

func installFromGameDepotCache(job jobs.Job, pool, instanceDir string, uid, gid int, logSender JobLogSender) (gameDepotCacheResult, error) {
	recipe, eligible := readGameDepotRecipe(job.Payload)
	if !eligible || !gameDepotCacheSupported() {
		if gameDepotRequiresReflink(job.Payload) {
			return gameDepotCacheResult{}, errors.New("shared gameserver storage is unavailable or the depot recipe is invalid")
		}
		return gameDepotCacheResult{}, nil
	}
	// Never replace an existing installation or data created before provisioning.
	empty, err := emptyGameDepotDirectory(instanceDir)
	if err != nil || !empty {
		if recipe.RequireReflink {
			if cache, err := findGameDepotPool(pool); err == nil {
				if _, existing, err := readGameDepotInstallation(cache, pool, instanceDir); err == nil && existing.Pending == nil && existing.Recipe.matches(recipe) {
					return gameDepotCacheResult{buildID: existing.Build, mode: "reflink", reused: true}, nil
				}
			}
			return gameDepotCacheResult{}, errors.New("shared gameserver storage requires an empty instance directory")
		}
		return gameDepotCacheResult{}, nil
	}
	if recipe.RequireReflink {
		if !probeSharedGameDepot(pool) {
			return gameDepotCacheResult{}, errors.New("shared gameserver storage requires reflinks and safe build exchanges in the instance storage pool")
		}
		if gameDepotCrossesMount(pool, instanceDir) {
			return gameDepotCacheResult{}, errors.New("shared gameserver storage requires the depot pool and the instance directory to be on the same mount")
		}
	}
	ctx, cancel := context.WithTimeout(context.Background(), 4*time.Hour)
	defer cancel()
	cache, err := openGameDepotPool(pool)
	if err != nil {
		if recipe.RequireReflink {
			return gameDepotCacheResult{}, fmt.Errorf("shared gameserver storage unavailable: %w", err)
		}
		log.Printf("game depot cache unavailable job=%s: %v", job.ID, err)
		return gameDepotCacheResult{}, nil
	}
	build, err := resolveGameDepotBuild(ctx, cache, recipe, time.Time{}, job.ID, logSender)
	if err != nil {
		if recipe.RequireReflink {
			return gameDepotCacheResult{}, fmt.Errorf("shared gameserver build unavailable: %w", err)
		}
		log.Printf("game depot cache unavailable job=%s: %v", job.ID, err)
		return gameDepotCacheResult{}, nil
	}
	mode, err := materializeGameDepot(ctx, pool, cache, build.tree, instanceDir, uid, gid, recipe.RequireReflink)
	if !recipe.RequireReflink && (errors.Is(err, unix.EXDEV) || errors.Is(err, unix.ENOTEMPTY) || errors.Is(err, unix.EEXIST)) {
		log.Printf("game depot cache could not publish job=%s; using the regular installation: %v", job.ID, err)
		return gameDepotCacheResult{}, nil
	}
	if err != nil {
		return gameDepotCacheResult{}, fmt.Errorf("materialize game depot: %w", err)
	}
	result := gameDepotCacheResult{buildID: build.id, mode: mode, reused: build.reused}
	if err := recordInstallGameDepotReceipt(job, pool, instanceDir, result); err != nil {
		return gameDepotCacheResult{}, fmt.Errorf("record the cached installation: %w", err)
	}
	log.Printf("game depot installation job=%s build=%s mode=%s reused=%t", job.ID, build.id, mode, build.reused)
	logGameDepot(job.ID, logSender, "Game files are ready.")
	return result, nil
}

func logGameDepot(jobID string, logSender JobLogSender, line string) {
	if logSender != nil && jobID != "" {
		logSender.Send(jobID, []string{line}, nil)
	}
}

func openGameDepotPool(pool string) (string, error) {
	return gameDepotPool(pool, true)
}

func findGameDepotPool(pool string) (string, error) {
	return gameDepotPool(pool, false)
}

func gameDepotPool(pool string, create bool) (string, error) {
	pool, err := filepath.EvalSymlinks(pool)
	if err != nil {
		return "", err
	}
	info, err := os.Stat(pool)
	if err != nil {
		return "", err
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok || stat.Uid != uint32(os.Geteuid()) || !info.IsDir() || info.Mode().Perm()&0o022 != 0 {
		return "", errors.New("gameserver storage pool must be owned by the agent and protected from other writers")
	}
	cache := filepath.Join(pool, gameDepotCacheName)
	if !create {
		if err := verifyGameDepotDirectory(cache, 0o711); err != nil {
			return "", err
		}
		if err := verifyGameDepotDirectory(filepath.Join(cache, "builds"), 0o700); err != nil {
			return "", err
		}
		return cache, nil
	}
	if err := ensureGameDepotDirectory(cache, 0o711); err != nil {
		return "", err
	}
	if err := ensureGameDepotDirectory(filepath.Join(cache, "builds"), 0o700); err != nil {
		return "", err
	}
	return cache, nil
}

func ensureGameDepotDirectory(path string, mode os.FileMode) error {
	if err := os.Mkdir(path, mode); err != nil && !errors.Is(err, os.ErrExist) {
		return err
	}
	if err := verifyGameDepotDirectory(path, mode); err != nil {
		return err
	}
	// umask can remove access needed by our unprivileged builder.
	return os.Chmod(path, mode)
}

func verifyGameDepotDirectory(path string, mode os.FileMode) error {
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok || stat.Uid != uint32(os.Geteuid()) || !info.IsDir() || info.Mode().Perm()&^mode != 0 {
		return fmt.Errorf("untrusted game depot directory %q", path)
	}
	return nil
}

func gameDepotRecipeDirectory(cache string, recipe gameDepotRecipe) string {
	name := fmt.Sprintf("steam-public-v1:%s:%s:%s", runtime.GOARCH, recipe.AppID, strings.Join(recipe.Platforms, ","))
	if recipe.Source != "" {
		name = fmt.Sprintf("official-archive-v1:%s:%s", runtime.GOARCH, recipe.Source)
	}
	if isRegisteredGameDepot(recipe.Source) {
		name = fmt.Sprintf("registered-linux-v1:%s:%s", runtime.GOARCH, recipe.Source)
	}
	key := sha256.Sum256([]byte(name))
	return filepath.Join(cache, "builds", fmt.Sprintf("%s-%x", recipe.identity(), key[:12]))
}

func lockGameDepot(ctx context.Context, path string) (func(), error) {
	fd, err := unix.Open(path, unix.O_RDWR|unix.O_CREAT|unix.O_CLOEXEC|unix.O_NOFOLLOW, 0o600)
	if err != nil {
		return nil, err
	}
	for {
		err = unix.Flock(fd, unix.LOCK_EX|unix.LOCK_NB)
		if err == nil {
			return func() { _ = unix.Close(fd) }, nil
		}
		if !errors.Is(err, unix.EWOULDBLOCK) && !errors.Is(err, unix.EINTR) {
			_ = unix.Close(fd)
			return nil, err
		}
		select {
		case <-ctx.Done():
			_ = unix.Close(fd)
			return nil, ctx.Err()
		case <-time.After(150 * time.Millisecond):
		}
	}
}

func resolveGameDepotBuild(ctx context.Context, cache string, recipe gameDepotRecipe, checkedAfter time.Time, jobID string, logSender JobLogSender) (gameDepotBuild, error) {
	recipeDir := gameDepotRecipeDirectory(cache, recipe)
	if err := ensureGameDepotDirectory(recipeDir, 0o700); err != nil {
		return gameDepotBuild{}, err
	}
	unlock, err := lockGameDepot(ctx, filepath.Join(recipeDir, "build.lock"))
	if err != nil {
		return gameDepotBuild{}, err
	}
	defer unlock()

	if isRegisteredGameDepot(recipe.Source) {
		return resolveRegisteredGameDepot(recipeDir, recipe)
	}

	lookup := filepath.Join(recipeDir, "public.json")
	var previousBuild string
	if data, err := os.ReadFile(lookup); err == nil {
		var index gameDepotIndex
		if json.Unmarshal(data, &index) == nil && depotBuildIDPattern.MatchString(index.BuildID) {
			tree := filepath.Join(recipeDir, index.BuildID)
			if err := verifyGameDepot(tree, recipe, index.BuildID); err == nil {
				if age := time.Since(index.CheckedAt); age >= 0 && age < gameDepotRefresh && !index.CheckedAt.Before(checkedAfter) {
					return gameDepotBuild{id: index.BuildID, tree: tree, reused: true}, nil
				}
				previousBuild = tree
			}
		}
	}
	if recipe.Source != "" {
		return resolveOfficialGameDepot(ctx, recipeDir, recipe, jobID, logSender)
	}

	// Serialise account creation across game recipes in this storage pool.
	accountUnlock, err := lockGameDepot(ctx, filepath.Join(cache, "builder.lock"))
	if err != nil {
		return gameDepotBuild{}, err
	}
	uid, gid, err := gameDepotBuilderIDs()
	accountUnlock()
	if err != nil {
		return gameDepotBuild{}, err
	}
	if !gameDepotBuilderCanTraverse(cache) {
		return gameDepotBuild{}, errors.New("the game depot account cannot traverse the gameserver storage pool")
	}
	workspace, err := os.MkdirTemp(cache, ".download-")
	if err != nil {
		return gameDepotBuild{}, err
	}
	defer func() { _ = os.RemoveAll(workspace) }()
	if err := os.Chown(workspace, uid, gid); err != nil {
		return gameDepotBuild{}, err
	}
	toolDir := filepath.Join(cache, ".steamcmd-"+filepath.Base(recipeDir))
	if err := prepareGameDepotToolDirectory(toolDir, uid, gid); err != nil {
		return gameDepotBuild{}, err
	}
	snippet := steamCmdInstallSnippet(toolDir)
	query := fmt.Sprintf(`"$STEAMCMD_EXEC" +login anonymous +app_info_update 1 +app_info_print %s +quit`, recipe.AppID)
	response, err := runGameDepotSteam(ctx, 3*time.Minute, workspace, query, snippet, "")
	if err != nil {
		return gameDepotBuild{}, errors.New("SteamCMD could not query the public build")
	}
	buildID, err := steamPublicDepotBuild(response, recipe.AppID)
	if err != nil {
		return gameDepotBuild{}, fmt.Errorf("SteamCMD public build: %w", err)
	}
	if !depotBuildIDPattern.MatchString(buildID) {
		return gameDepotBuild{}, errors.New("invalid Steam public build identifier")
	}
	checkedAt := time.Now().UTC()
	tree := filepath.Join(recipeDir, buildID)
	if err := verifyGameDepot(tree, recipe, buildID); err == nil {
		if err := writeGameDepotIndex(lookup, gameDepotIndex{BuildID: buildID, CheckedAt: checkedAt}); err != nil {
			return gameDepotBuild{}, err
		}
		return gameDepotBuild{id: buildID, tree: tree, reused: true}, nil
	}
	if _, err := os.Lstat(tree); !errors.Is(err, os.ErrNotExist) {
		return gameDepotBuild{}, errors.New("existing cached build did not pass validation")
	}

	download := filepath.Join(workspace, "server")
	if previousBuild != "" && recipe.RequireReflink {
		// Give SteamCMD an isolated working copy of the preceding build to
		// reuse existing depot blocks and download only the upstream changes.
		if _, err := cloneGameBuild(ctx, previousBuild, download); err != nil {
			return gameDepotBuild{}, fmt.Errorf("prepare a copy of the previous game build: %w", err)
		}
		if err := setGameDepotTreeOwner(download, uid, gid); err != nil {
			return gameDepotBuild{}, err
		}
	}
	logGameDepot(jobID, logSender, "Preparing game files from Steam.")
	for _, command := range buildGameDepotSteamCommands(recipe, download) {
		output, err := runGameDepotSteam(ctx, 2*time.Hour, workspace, command, snippet, steamCmdClientSnippet(toolDir, download))
		if err != nil {
			return gameDepotBuild{}, errors.New("SteamCMD could not download the build")
		}
		if err := steamCmdInstallError(output, recipe.AppID); err != nil {
			return gameDepotBuild{}, fmt.Errorf("SteamCMD gameserver download: %w", err)
		}
		if !steamCmdInstallSucceeded(output, recipe.AppID) {
			return gameDepotBuild{}, errors.New("SteamCMD did not confirm the depot installation")
		}
	}
	if err := prepareSteamDepotExecutable(download, recipe, uid); err != nil {
		return gameDepotBuild{}, fmt.Errorf("prepare Steam gameserver executable: %w", err)
	}
	if recipe.AppID == "2394010" && slices.Contains(recipe.Platforms, "linux") {
		if err := verifyDownloadedPalworldSteamClient(download, uid); err != nil {
			return gameDepotBuild{}, err
		}
	}
	// The upstream build can change between the metadata request and the download.
	if err := verifyGameDepot(download, recipe, buildID); err != nil {
		return gameDepotBuild{}, err
	}
	staging, err := os.MkdirTemp(recipeDir, ".publish-")
	if err != nil {
		return gameDepotBuild{}, err
	}
	defer func() { _ = os.RemoveAll(staging) }()
	if _, err := cloneGameBuild(ctx, download, staging); err != nil {
		return gameDepotBuild{}, fmt.Errorf("seal game depot build: %w", err)
	}
	if err := os.Rename(staging, tree); err != nil {
		return gameDepotBuild{}, fmt.Errorf("publish game depot build: %w", err)
	}
	if err := writeGameDepotIndex(lookup, gameDepotIndex{BuildID: buildID, CheckedAt: checkedAt}); err != nil {
		return gameDepotBuild{}, err
	}
	return gameDepotBuild{id: buildID, tree: tree}, nil
}

// Some Linux depots ship native launchers or binaries without the executable manifest flag.
func prepareSteamDepotExecutable(directory string, recipe gameDepotRecipe, uid int) error {
	if recipe.Source != "" || !slices.Contains(recipe.Platforms, "linux") {
		return nil
	}
	profile, supported := gameDepotProfile(recipe.AppID)
	if !supported || len(profile.Executables) == 0 {
		return nil
	}
	dir, err := openGameDepotOverlayDirectory(directory)
	if err != nil {
		return err
	}
	defer func() { _ = dir.Close() }()
	for _, path := range profile.Executables {
		if err := addSteamDepotOwnerExecute(int(dir.Fd()), path, uid); err != nil {
			return fmt.Errorf("%q: %w", path, err)
		}
	}
	return nil
}

func addSteamDepotOwnerExecute(parentFD int, path string, uid int) error {
	file, err := openGameDepotOverlayChild(parentFD, path, unix.O_RDONLY)
	if err != nil {
		return err
	}
	defer func() { _ = file.Close() }()
	info, err := file.Stat()
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() {
		return errors.New("executable must be a regular file")
	}
	permissions := info.Mode().Perm()
	if permissions&0o100 != 0 {
		return nil
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok || stat.Uid != uint32(uid) || stat.Nlink != 1 {
		return errors.New("repairing the executable requires a file owned by the builder with exactly one link")
	}
	return file.Chmod(permissions | 0o100)
}

func verifyDownloadedPalworldSteamClient(directory string, uid int) error {
	dir, err := openGameDepotOverlayDirectory(directory)
	if err != nil {
		return err
	}
	defer func() { _ = dir.Close() }()
	for _, path := range []string{palworldSteamClient, palworldSteamClientFallback} {
		file, err := openGameDepotOverlayChild(int(dir.Fd()), path, unix.O_PATH)
		if errors.Is(err, os.ErrNotExist) {
			continue
		}
		if err != nil {
			return fmt.Errorf("verify Palworld Steamworks runtime %q: %w", path, err)
		}
		info, err := file.Stat()
		_ = file.Close()
		if err != nil {
			return fmt.Errorf("verify Palworld Steamworks runtime %q: %w", path, err)
		}
		owner, _ := fileOwnerIDs(info)
		if !info.Mode().IsRegular() || info.Size() == 0 || owner != uid {
			return fmt.Errorf("expected a nonempty, builder-owned Palworld Steamworks runtime at %q", path)
		}
		return nil
	}
	return fmt.Errorf("missing Palworld Steamworks runtime: expected %q or %q from SteamCMD", palworldSteamClient, palworldSteamClientFallback)
}

func prepareGameDepotToolDirectory(path string, uid, gid int) error {
	if err := os.Mkdir(path, 0o700); err == nil {
		return os.Chown(path, uid, gid)
	} else if !errors.Is(err, os.ErrExist) {
		return err
	}
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok || !info.IsDir() || stat.Uid != uint32(uid) || stat.Gid != uint32(gid) || info.Mode().Perm()&0o077 != 0 {
		return errors.New("untrusted SteamCMD cache directory")
	}
	return nil
}

func gameDepotBuilderIDs() (int, int, error) {
	gameDepotAccountLock.Lock()
	defer gameDepotAccountLock.Unlock()
	if err := ensureGroup(gameDepotCacheAccount); err != nil {
		return 0, 0, err
	}
	if err := ensureUser(gameDepotCacheAccount, gameDepotCacheAccount, "/nonexistent"); err != nil {
		return 0, 0, err
	}
	uid, gid, err := lookupIDs(gameDepotCacheAccount, gameDepotCacheAccount)
	if err == nil && (uid == 0 || gid == 0) {
		err = errors.New("game depot builder needs a dedicated unprivileged account")
	}
	return uid, gid, err
}

func buildGameDepotSteamCommands(recipe gameDepotRecipe, installDir string) []string {
	commands := make([]string, 0, len(recipe.Platforms))
	for _, platform := range recipe.Platforms {
		command := buildSteamCmdCommand("$STEAMCMD_EXEC", installDir, recipe.AppID, true)
		if len(recipe.Platforms) > 1 || platform == "windows" {
			command = strings.Replace(command, " +force_install_dir ", " +@sSteamCmdForcePlatformType "+platform+" +force_install_dir ", 1)
		}
		commands = append(commands, command)
	}
	return commands
}

func gameDepotSteamShell(workspace, command, setup, post string) string {
	cmd := buildSniperInstallShellCommand(workspace, command, setup, post)
	return "env -i HOME=" + shellEscape(workspace) + " TMPDIR=" + shellEscape(workspace) + " PATH=/usr/local/bin:/usr/bin:/bin LANG=C /bin/sh -c " + shellEscape(cmd)
}

func runGameDepotSteam(ctx context.Context, limit time.Duration, workspace, command, setup, post string) (string, error) {
	ctx, cancel := context.WithTimeout(ctx, limit)
	defer cancel()
	cmd := exec.CommandContext(ctx, "runuser", "-u", gameDepotCacheAccount, "--", "/bin/sh", "-c", gameDepotSteamShell(workspace, command, setup, post))
	cmd.WaitDelay = 2 * time.Second
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	cmd.Cancel = func() error {
		if err := unix.Kill(-cmd.Process.Pid, unix.SIGKILL); errors.Is(err, unix.ESRCH) {
			return os.ErrProcessDone
		} else {
			return err
		}
	}
	var output gameDepotQueryOutput
	cmd.Stdout = &output
	cmd.Stderr = os.Stderr
	err := cmd.Run()
	return output.buffer.String(), err
}

type gameDepotQueryOutput struct{ buffer bytes.Buffer }

func (output *gameDepotQueryOutput) Write(data []byte) (int, error) {
	if output.buffer.Len()+len(data) > 8<<20 {
		return 0, errors.New("SteamCMD returned too much build metadata")
	}
	return output.buffer.Write(data)
}

func verifyGameDepot(directory string, recipe gameDepotRecipe, expected string) error {
	if recipe.Source != "" {
		if isRegisteredGameDepot(recipe.Source) {
			if err := verifyGameDepotDirectory(directory, 0o700); err != nil {
				return err
			}
		}
		build, err := readOfficialGameArchiveMarker(directory, officialArchiveBuildMarker, 64)
		if err != nil || string(build) != expected {
			return fmt.Errorf("verified publisher archive did not match public build %s", expected)
		}
		var steamApp string
		switch recipe.Source {
		case "dayz":
			steamApp = "223350"
		case "arma3":
			steamApp = "233780"
		}
		if steamApp != "" {
			actual, err := steamInstalledDepotBuild(directory, steamApp)
			if err != nil || actual != expected {
				return fmt.Errorf("publisher snapshot must include the installed Steam build %s for app %s", expected, steamApp)
			}
		}
	} else {
		actual, err := steamInstalledDepotBuild(directory, recipe.AppID)
		if err != nil || actual != expected {
			return fmt.Errorf("installed Steam game build did not match public build %s", expected)
		}
	}
	profile, supported := recipe.profile()
	if !supported {
		return nil
	}
	root, err := os.OpenRoot(directory)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()

	game, err := root.Lstat(profile.GameDirectory)
	if err != nil || !game.IsDir() {
		return fmt.Errorf("depot %s is missing the game directory %s", recipe.identity(), profile.GameDirectory)
	}
	for _, path := range profile.Executables {
		info, err := root.Lstat(path)
		if err != nil || !info.Mode().IsRegular() || info.Mode().Perm()&0o100 == 0 {
			return fmt.Errorf("depot %s is missing the executable %s", recipe.identity(), path)
		}
	}
	for _, path := range profile.RequiredFiles {
		info, err := root.Lstat(path)
		if err != nil || !info.Mode().IsRegular() {
			return fmt.Errorf("depot %s is missing the runtime file %s", recipe.identity(), path)
		}
	}
	switch recipe.Source {
	case "hytale":
		return verifyHytaleSharedDepot(root)
	case "windrose":
		return verifyWindroseSharedSnapshot(root)
	}
	if profile.MergeSevenDaysConfig && recipe.RequireReflink {
		data, _, err := readSevenDaysDepotConfig(root)
		if err != nil {
			return err
		}
		if _, err := parseSevenDaysDepotConfig(data); err != nil {
			return fmt.Errorf("validate Steam gameserver settings: %w", err)
		}
	}
	return nil
}

func writeGameDepotIndex(path string, index gameDepotIndex) error {
	data, err := json.Marshal(index)
	if err != nil {
		return err
	}
	return writeFileAtomic(path, data, 0o600)
}

func emptyGameDepotDirectory(path string) (bool, error) {
	directory, err := os.Open(path)
	if err != nil {
		return false, err
	}
	defer func() { _ = directory.Close() }()
	_, err = directory.Readdirnames(1)
	if errors.Is(err, io.EOF) {
		return true, nil
	}
	return false, err
}

func materializeGameDepot(ctx context.Context, pool, cache, tree, instanceDir string, uid, gid int, requireReflink bool) (string, error) {
	stage, err := os.MkdirTemp(filepath.Join(cache, "builds"), ".instance-")
	if err != nil {
		return "", err
	}
	defer func() { _ = os.RemoveAll(stage) }()
	mode, err := cloneGameBuild(ctx, tree, stage)
	if err != nil {
		return "", err
	}
	if requireReflink && mode != "reflink" {
		return "", errors.New("the complete game build could not be cloned using reflinks")
	}
	if err := setGameDepotTreeOwner(stage, uid, gid); err != nil {
		return "", err
	}

	relative, err := filepath.Rel(pool, instanceDir)
	if err != nil || !filepath.IsLocal(relative) || relative == "." {
		return "", errors.New("instance is outside the gameserver storage pool")
	}
	parent, err := openGameDepotInstanceParent(pool, filepath.Dir(relative))
	if err != nil {
		return "", err
	}
	defer func() { _ = parent.Close() }()
	stageParent, err := os.Open(filepath.Dir(stage))
	if err != nil {
		return "", err
	}
	defer func() { _ = stageParent.Close() }()
	// The kernel only replaces an empty destination directory. The open parent
	// pins the destination even if a tenant changes a path during publication.
	if err := unix.Renameat(int(stageParent.Fd()), filepath.Base(stage), int(parent.Fd()), filepath.Base(relative)); err != nil {
		return "", err
	}
	return mode, nil
}

func setGameDepotTreeOwner(stage string, uid, gid int) error {
	if err := filepath.WalkDir(stage, func(path string, _ os.DirEntry, err error) error {
		if err != nil {
			return err
		}
		return os.Lchown(path, uid, gid)
	}); err != nil {
		return err
	}
	return os.Chmod(stage, instanceDirMode)
}

func openGameDepotInstanceParent(pool, relative string) (*os.File, error) {
	root, err := os.OpenRoot(pool)
	if err != nil {
		return nil, err
	}
	if relative != "." {
		for part := range strings.SplitSeq(relative, string(filepath.Separator)) {
			next, err := openGameSwitchDirectory(root, part)
			_ = root.Close()
			if err != nil {
				return nil, err
			}
			root = next
		}
	}
	defer func() { _ = root.Close() }()
	return root.Open(".")
}
