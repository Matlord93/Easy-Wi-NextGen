//go:build linux

package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"easywi/agent/internal/jobs"
	"golang.org/x/sys/unix"
)

const standaloneArchiveMarker = ".easywi-standalone-archive"

type standaloneArchiveVersion struct {
	Source  string `json:"source"`
	Build   string `json:"build"`
	Version string `json:"version"`
}

func installedStandaloneOfficialArchive(path, source string) (officialGameArchive, error) {
	raw, err := readOfficialGameArchiveMarker(path, standaloneArchiveMarker, 1024)
	if errors.Is(err, os.ErrNotExist) {
		return officialGameArchive{}, nil
	}
	if err != nil {
		return officialGameArchive{}, err
	}
	var release standaloneArchiveVersion
	if json.Unmarshal(raw, &release) != nil || release.Source != source ||
		!depotBuildIDPattern.MatchString(release.Build) {
		return officialGameArchive{}, errors.New("invalid standalone publisher installation")
	}
	recipe := gameDepotRecipe{Source: source, Platforms: []string{"linux"}}
	if err := verifyGameDepot(path, recipe, release.Build); err != nil {
		return officialGameArchive{}, err
	}
	return officialGameArchive{ID: release.Build, Version: release.Version}, nil
}

func readOfficialGameArchiveMarker(path, name string, limit int64) ([]byte, error) {
	dir, err := openGameDepotOverlayDirectory(path)
	if err != nil {
		return nil, err
	}
	defer func() { _ = dir.Close() }()
	marker, err := openGameDepotOverlayChild(int(dir.Fd()), name, unix.O_RDONLY)
	if err != nil {
		return nil, err
	}
	defer func() { _ = marker.Close() }()
	stat, err := marker.Stat()
	if err != nil || !stat.Mode().IsRegular() {
		return nil, errors.New("invalid publisher archive marker")
	}
	data, err := io.ReadAll(io.LimitReader(marker, limit+1))
	if err != nil || int64(len(data)) > limit {
		return nil, errors.New("invalid publisher archive marker")
	}
	return data, nil
}

func stageStandaloneOfficialArchive(job jobs.Job, pool, source string, uid, gid int, logSender JobLogSender) (officialGameArchive, string, error) {
	if !slices.Contains(availableStandaloneOfficialArchives(), source) {
		return officialGameArchive{}, "", errors.New("the agent does not support this standalone publisher archive")
	}
	info, err := os.Stat(pool)
	if err != nil || !info.IsDir() || !isPrivateGameBuildDestination(info) {
		return officialGameArchive{}, "", errors.New("publisher installation requires a protected gameserver storage pool")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 45*time.Minute)
	defer cancel()
	release, err := queryOfficialArchive(ctx, source)
	if err != nil {
		return officialGameArchive{}, "", fmt.Errorf("check the publisher release: %w", err)
	}
	if !depotBuildIDPattern.MatchString(release.ID) {
		return officialGameArchive{}, "", errors.New("invalid publisher build identifier")
	}
	directory, err := os.MkdirTemp(pool, ".easywi-official-")
	if err != nil {
		return officialGameArchive{}, "", err
	}
	prepared := false
	defer func() {
		if !prepared {
			_ = os.RemoveAll(directory)
		}
	}()
	stage := filepath.Join(directory, "server")
	if err := os.Mkdir(stage, 0o700); err != nil {
		return officialGameArchive{}, "", err
	}
	logGameDepot(job.ID, logSender, "Preparing a private installation from the official publisher archive.")
	if err := prepareStandaloneOfficialArchive(ctx, source, release, stage, uid, gid); err != nil {
		return officialGameArchive{}, "", err
	}
	prepared = true
	return release, directory, nil
}

func prepareStandaloneOfficialArchive(ctx context.Context, source string, release officialGameArchive, stage string, uid, gid int) error {
	if err := installOfficialArchive(ctx, source, release, stage); err != nil {
		return fmt.Errorf("prepare publisher archive: %w", err)
	}
	root, err := os.OpenRoot(stage)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	data, err := json.Marshal(standaloneArchiveVersion{Source: source, Build: release.ID, Version: release.Version})
	if err != nil {
		return err
	}
	for path, content := range map[string]string{
		officialArchiveBuildMarker: release.ID,
		standaloneArchiveMarker:    string(data),
	} {
		if err := writePublisherArchiveEntry(root, path, 0o600, int64(len(content)), strings.NewReader(content)); err != nil {
			return err
		}
	}
	if err := verifyGameDepot(stage, gameDepotRecipe{Source: source, Platforms: []string{"linux"}}, release.ID); err != nil {
		return err
	}
	if uid >= 0 && gid >= 0 {
		return setGameDepotTreeOwner(stage, uid, gid)
	}
	return nil
}

func activateStandaloneOfficialArchive(pool, instanceDir, directory, source string, uid, gid int) (finish func(bool), err error) {
	stage := filepath.Join(directory, "server")
	liveID, err := gameDepotDirectoryID(instanceDir)
	if err != nil {
		return nil, err
	}
	stageID, err := gameDepotDirectoryID(stage)
	if err != nil {
		return nil, err
	}
	if err := verifyGameSwitchRemovals("", []string{instanceDir}); err != nil {
		return nil, err
	}
	profile, _ := officialArchiveProfile(source)
	// With no common baseline, the verified successor identifies publisher
	// paths. Keep mutable settings and all other non-conflicting customer data.
	profile.UnmodifiedPaths = nil
	if err := mergeGameDepotOverlay(instanceDir, "", stage, uid, gid, profile); err != nil {
		return nil, err
	}
	if err := setGameDepotTreeOwner(stage, uid, gid); err != nil {
		return nil, err
	}
	finish = func(commit bool) {
		if !commit {
			id, idErr := gameDepotDirectoryID(instanceDir)
			if idErr != nil || (id != liveID && id != stageID) {
				log.Printf("retaining publisher archive staging directory %s after unexpected instance change", directory)
				return
			}
			if id == stageID {
				if err := exchangeGameDepotDirectories(pool, instanceDir, stage, stageID, liveID); err != nil {
					log.Printf("restore the prior publisher installation from %s: %v", directory, err)
					return
				}
			}
		}
		if err := verifyGameSwitchRemovals("", []string{directory}); err == nil {
			if err := os.RemoveAll(directory); err != nil {
				log.Printf("remove publisher archive staging directory %s: %v", directory, err)
			}
		}
	}
	return finish, exchangeGameDepotDirectories(pool, instanceDir, stage, liveID, stageID)
}
