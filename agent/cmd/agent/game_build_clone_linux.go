package main

import (
	"errors"
	"os"
	"syscall"

	"golang.org/x/sys/unix"
)

func isPrivateGameBuildDestination(info os.FileInfo) bool {
	stat, ok := info.Sys().(*syscall.Stat_t)
	return ok && stat.Uid == uint32(os.Geteuid()) && info.Mode().Perm()&0o022 == 0
}

func tryGameBuildReflink(destination, source *os.File) (bool, error) {
	err := unix.IoctlFileClone(int(destination.Fd()), int(source.Fd()))
	if err == nil {
		return true, nil
	}
	if errors.Is(err, unix.EOPNOTSUPP) || errors.Is(err, unix.EXDEV) ||
		errors.Is(err, unix.ENOTTY) || errors.Is(err, unix.ENOSYS) || errors.Is(err, unix.EINVAL) {
		return false, nil
	}
	return false, err
}
