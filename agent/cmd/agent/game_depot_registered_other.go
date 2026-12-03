//go:build !linux

package main

import "errors"

func runGameDepotCLI(_ []string) error {
	return errors.New("game depot registration requires Linux")
}

func registeredGameDepotsForPool(_ string) []string {
	return nil
}
