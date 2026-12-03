package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
)

type gameBuildReflinker func(destination, source *os.File) (bool, error)

// cloneGameBuild materializes a trusted, immutable build in a private staging
// directory. Its callers own both roots and must keep the staging tree private
// until it is complete.
func cloneGameBuild(ctx context.Context, source, destination string) (string, error) {
	return cloneGameBuildWith(ctx, source, destination, tryGameBuildReflink)
}

func cloneGameBuildWith(ctx context.Context, source, destination string, reflink gameBuildReflinker) (_ string, err error) {
	if err := ctx.Err(); err != nil {
		return "", err
	}
	if !filepath.IsAbs(source) || source != filepath.Clean(source) ||
		!filepath.IsAbs(destination) || destination != filepath.Clean(destination) {
		return "", errors.New("game build clone paths must be clean and absolute")
	}
	sourceInfo, err := os.Lstat(source)
	if err != nil {
		return "", err
	}
	if !sourceInfo.IsDir() {
		return "", errors.New("game build source must be a regular directory")
	}
	sourceRoot, err := os.OpenRoot(source)
	if err != nil {
		return "", err
	}
	defer func() { _ = sourceRoot.Close() }()
	if err := verifyGameBuildRoot(sourceRoot, sourceInfo); err != nil {
		return "", err
	}

	parentPath, name := filepath.Dir(destination), filepath.Base(destination)
	parent, err := os.OpenRoot(parentPath)
	if err != nil {
		return "", err
	}
	defer func() { _ = parent.Close() }()
	if err := verifyGameBuildCloneOverlap(source, parentPath, name); err != nil {
		return "", err
	}
	destinationRoot, created, err := openGameBuildDestination(parent, name)
	if err != nil {
		return "", err
	}
	defer func() {
		if err != nil {
			err = errors.Join(err, cleanGameBuildDestination(parent, destinationRoot, name, created))
		}
		_ = destinationRoot.Close()
	}()

	cloner := gameBuildCloner{reflink: reflink}
	if err := cloner.cloneDirectory(ctx, sourceRoot, destinationRoot); err != nil {
		return "", err
	}
	if err := ctx.Err(); err != nil {
		return "", err
	}
	if cloner.reflinked && !cloner.copied {
		return "reflink", nil
	}
	return "copy", nil
}

func verifyGameBuildCloneOverlap(source, parentPath, name string) error {
	sourcePath, err := filepath.EvalSymlinks(source)
	if err != nil {
		return err
	}
	parentPath, err = filepath.EvalSymlinks(parentPath)
	if err != nil {
		return err
	}
	destinationPath := filepath.Join(parentPath, name)
	if gameBuildPathContains(sourcePath, destinationPath) || gameBuildPathContains(destinationPath, sourcePath) {
		return errors.New("game build source and destination overlap")
	}
	return nil
}

func gameBuildPathContains(root, path string) bool {
	relative, err := filepath.Rel(root, path)
	return err == nil && filepath.IsLocal(relative)
}

func openGameBuildDestination(parent *os.Root, name string) (destination *os.Root, created bool, err error) {
	mkdirErr := parent.Mkdir(name, 0o700)
	created = mkdirErr == nil
	if !created && !errors.Is(mkdirErr, os.ErrExist) {
		return nil, false, mkdirErr
	}
	defer func() {
		if err != nil && created {
			err = errors.Join(err, parent.Remove(name))
		}
	}()
	info, err := parent.Lstat(name)
	if err != nil {
		return nil, created, err
	}
	if !info.IsDir() || !isPrivateGameBuildDestination(info) {
		return nil, created, errors.New("game build destination must be a private directory owned by the agent")
	}
	root, err := parent.OpenRoot(name)
	if err != nil {
		return nil, created, err
	}
	if err = verifyGameBuildRoot(root, info); err != nil {
		_ = root.Close()
		return nil, created, err
	}
	entries, err := fs.ReadDir(root.FS(), ".")
	if err != nil || len(entries) != 0 {
		_ = root.Close()
		return nil, created, errors.Join(err, errors.New("game build destination must be empty"))
	}
	return root, created, nil
}

func verifyGameBuildRoot(root *os.Root, expected os.FileInfo) error {
	info, err := root.Stat(".")
	if err != nil {
		return err
	}
	if !os.SameFile(info, expected) {
		return errors.New("game build directory changed while opening")
	}
	return nil
}

func cleanGameBuildDestination(parent, destination *os.Root, name string, created bool) error {
	entries, err := fs.ReadDir(destination.FS(), ".")
	if err != nil {
		return err
	}
	for _, entry := range entries {
		err = errors.Join(err, destination.RemoveAll(entry.Name()))
	}
	if created && err == nil {
		// Check the leaf again so cleanup cannot remove a replaced directory.
		info, inspectErr := parent.Lstat(name)
		if inspectErr != nil {
			return inspectErr
		}
		if err := verifyGameBuildRoot(destination, info); err != nil {
			return err
		}
		return parent.Remove(name)
	}
	return err
}

type gameBuildCloner struct {
	reflink   gameBuildReflinker
	reflinked bool
	copied    bool
}

func (c *gameBuildCloner) cloneDirectory(ctx context.Context, source, destination *os.Root) error {
	entries, err := fs.ReadDir(source.FS(), ".")
	if err != nil {
		return err
	}
	for _, entry := range entries {
		if err := ctx.Err(); err != nil {
			return err
		}
		name := entry.Name()
		info, err := source.Lstat(name)
		if err != nil {
			return err
		}
		switch {
		case info.IsDir():
			err = c.cloneSubdirectory(ctx, source, destination, name, info)
		case info.Mode().IsRegular():
			err = c.cloneFile(ctx, source, destination, name, info)
		default:
			err = errors.New("links and special files are not allowed in game builds")
		}
		if err != nil {
			return fmt.Errorf("clone game build entry %q: %w", name, err)
		}
	}
	return nil
}

func (c *gameBuildCloner) cloneSubdirectory(ctx context.Context, source, destination *os.Root, name string, info os.FileInfo) error {
	sourceDir, err := source.OpenRoot(name)
	if err != nil {
		return err
	}
	defer func() { _ = sourceDir.Close() }()
	if err := verifyGameBuildRoot(sourceDir, info); err != nil {
		return err
	}
	if err := destination.Mkdir(name, 0o700); err != nil {
		return err
	}
	destinationDir, err := destination.OpenRoot(name)
	if err != nil {
		return err
	}
	defer func() { _ = destinationDir.Close() }()
	return c.cloneDirectory(ctx, sourceDir, destinationDir)
}

func (c *gameBuildCloner) cloneFile(ctx context.Context, source, destination *os.Root, name string, info os.FileInfo) (err error) {
	sourceFile, err := source.Open(name)
	if err != nil {
		return err
	}
	defer func() { _ = sourceFile.Close() }()
	actual, err := sourceFile.Stat()
	if err != nil {
		return err
	}
	if !os.SameFile(info, actual) || !actual.Mode().IsRegular() {
		return errors.New("game build file changed while opening")
	}
	// Published base files may be read-only. The new inode belongs to the
	// instance and can be modified. Preserve only the executable bit.
	mode := os.FileMode(0o600)
	if info.Mode().Perm()&0o111 != 0 {
		mode |= 0o100
	}
	destFile, err := destination.OpenFile(name, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode)
	if err != nil {
		return err
	}
	defer func() { err = errors.Join(err, destFile.Close()) }()
	if err := destFile.Chmod(mode); err != nil {
		return err
	}
	cloned, err := c.reflink(destFile, sourceFile)
	if err != nil {
		return err
	}
	if cloned {
		c.reflinked = true
		return nil
	}
	if err := destFile.Truncate(0); err != nil {
		return err
	}
	if _, err := io.Copy(destFile, gameBuildCloneReader{ctx: ctx, Reader: sourceFile}); err != nil {
		return err
	}
	c.copied = true
	return nil
}

type gameBuildCloneReader struct {
	ctx context.Context
	io.Reader
}

func (r gameBuildCloneReader) Read(buffer []byte) (int, error) {
	if err := r.ctx.Err(); err != nil {
		return 0, err
	}
	return r.Reader.Read(buffer)
}
