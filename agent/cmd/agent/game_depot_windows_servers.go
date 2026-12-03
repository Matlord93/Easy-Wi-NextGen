package main

const conanEnhancedLinuxExecutable = "ConanSandbox/Binaries/Linux/ConanSandboxServer-Linux-Shipping"

func conanEnhancedDepotProfile() gameDepotUpdateProfile {
	const wrapper = "ConanSandboxServer.sh"
	const dreamworld = "ConanSandbox/Binaries/Linux/libDreamworld.so"
	const globalContainer = "ConanSandbox/Content/Paks/global.utoc"
	return gameDepotUpdateProfile{
		GameDirectory: "ConanSandbox",
		Executables:   []string{conanEnhancedLinuxExecutable},
		RequiredFiles: []string{wrapper, dreamworld, globalContainer},
		MutablePaths: []string{
			"ConanSandbox/Saved",
			"ConanSandbox/Mods",
			"steamapps/workshop",
		},
		DeferRunningAutoApply: true,
		RequireStopped:        true,
		UnmodifiedPaths: []string{
			wrapper,
			conanEnhancedLinuxExecutable,
			dreamworld,
			globalContainer,
		},
	}
}
