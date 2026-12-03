//go:build linux

package main

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"time"
)

const officialArchiveBuildMarker = ".easywi-publisher-build"

func resolveOfficialGameDepot(ctx context.Context, recipeDir string, recipe gameDepotRecipe, jobID string, logSender JobLogSender) (gameDepotBuild, error) {
	var build officialGameArchive
	var err error
	if recipe.Source == "fivem" {
		build, err = queryFiveMArchive(ctx)
	} else {
		build, err = queryOfficialArchive(ctx, recipe.Source)
	}
	if err != nil {
		return gameDepotBuild{}, fmt.Errorf("check the publisher build: %w", err)
	}
	if !depotBuildIDPattern.MatchString(build.ID) {
		return gameDepotBuild{}, errors.New("invalid publisher build identifier")
	}
	index := gameDepotIndex{BuildID: build.ID, CheckedAt: time.Now().UTC()}
	tree := filepath.Join(recipeDir, build.ID)
	lookup := filepath.Join(recipeDir, "public.json")
	if err := verifyGameDepot(tree, recipe, build.ID); err == nil {
		if err := writeGameDepotIndex(lookup, index); err != nil {
			return gameDepotBuild{}, err
		}
		return gameDepotBuild{id: build.ID, tree: tree, reused: true}, nil
	}
	if _, err := os.Lstat(tree); !errors.Is(err, os.ErrNotExist) {
		return gameDepotBuild{}, errors.New("existing cached publisher build did not pass validation")
	}

	stage, err := os.MkdirTemp(recipeDir, ".publisher-")
	if err != nil {
		return gameDepotBuild{}, err
	}
	defer func() { _ = os.RemoveAll(stage) }()
	logGameDepot(jobID, logSender, "Preparing game files from the publisher.")
	if recipe.Source == "fivem" {
		err = installFiveMArchive(ctx, build, stage)
	} else {
		err = installOfficialArchive(ctx, recipe.Source, build, stage)
	}
	if err != nil {
		return gameDepotBuild{}, fmt.Errorf("prepare publisher archive: %w", err)
	}
	marker, err := os.OpenFile(filepath.Join(stage, officialArchiveBuildMarker), os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600)
	if err != nil {
		return gameDepotBuild{}, err
	}
	_, writeErr := marker.WriteString(build.ID)
	if err := errors.Join(writeErr, marker.Sync(), marker.Close()); err != nil {
		return gameDepotBuild{}, err
	}
	if err := verifyGameDepot(stage, recipe, build.ID); err != nil {
		return gameDepotBuild{}, err
	}
	if err := os.Rename(stage, tree); err != nil {
		return gameDepotBuild{}, err
	}
	if err := writeGameDepotIndex(lookup, index); err != nil {
		return gameDepotBuild{}, err
	}
	return gameDepotBuild{id: build.ID, tree: tree}, nil
}
