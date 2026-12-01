package main

import (
	"bufio"
	"net"
	"os"
	"path/filepath"
	"runtime"
	"sort"
	"strconv"
	"strings"

	"easywi/agent/internal/config"
)

const rolesDir = "/etc/easywi/roles.d"

func collectRoles() []string {
	roles := []string{}
	roles = append(roles, rolesFromEnv()...)
	roles = append(roles, rolesFromDir(rolesDir)...)
	return normalizeRoles(roles)
}

func rolesFromEnv() []string {
	raw := strings.TrimSpace(os.Getenv("EASYWI_ROLES"))
	if raw == "" {
		return nil
	}
	fields := strings.FieldsFunc(raw, func(r rune) bool {
		return r == ',' || r == ';' || r == ' ' || r == '\n' || r == '\t'
	})
	roles := make([]string, 0, len(fields))
	for _, field := range fields {
		field = strings.TrimSpace(field)
		if field != "" {
			roles = append(roles, field)
		}
	}
	return roles
}

func rolesFromDir(path string) []string {
	entries, err := os.ReadDir(path)
	if err != nil {
		return nil
	}

	roles := []string{}
	for _, entry := range entries {
		if entry.IsDir() {
			continue
		}
		role := roleFromFile(filepath.Join(path, entry.Name()))
		if role == "" {
			continue
		}
		roles = append(roles, role)
	}
	return roles
}

func roleFromFile(path string) string {
	file, err := os.Open(path)
	if err != nil {
		return ""
	}
	defer func() {
		_ = file.Close()
	}()

	scanner := bufio.NewScanner(file)
	for scanner.Scan() {
		line := strings.TrimSpace(scanner.Text())
		if line == "" || strings.HasPrefix(line, "#") || strings.HasPrefix(line, ";") {
			continue
		}
		key, value, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		if strings.EqualFold(strings.TrimSpace(key), "role") {
			value = strings.TrimSpace(value)
			if value != "" {
				return value
			}
		}
	}

	base := strings.TrimSuffix(filepath.Base(path), filepath.Ext(path))
	return strings.TrimSpace(base)
}

func normalizeRoles(raw []string) []string {
	seen := map[string]bool{}
	roles := []string{}
	for _, role := range raw {
		role = strings.TrimSpace(role)
		if role == "" {
			continue
		}
		canonical := canonicalRoleName(role)
		key := strings.ToLower(canonical)
		if key == "" || seen[key] {
			continue
		}
		seen[key] = true
		roles = append(roles, canonical)
	}
	return roles
}

func canonicalRoleName(role string) string {
	switch strings.ToLower(strings.TrimSpace(role)) {
	case "web":
		return "Web"
	case "mail":
		return "Mail"
	case "dns":
		return "DNS"
	case "game":
		return "Game"
	case "db":
		return "DB"
	case "core":
		return "Core"
	case "ts3":
		return "TS3"
	case "ts6":
		return "TS6"
	case "sinusbot":
		return "Sinusbot"
	case "kvm":
		return "KVM"
	default:
		return strings.TrimSpace(role)
	}
}

func collectMetadata(cfg config.Config) map[string]any {
	metadata := map[string]any{
		"ts6_supported":                detectTS6Support(),
		"rental_backup_delete_version": 1,
		"kvm_managed":                  kvmCapabilities(),
		"platform_family":              runtime.GOOS,
		"minecraft_managed_install":    runtime.GOOS == "linux",
		"instance_runtime_limits":      runtime.GOOS == "linux",
		"gameserver_runtime_status":    runtime.GOOS == "linux",
		"gameserver_game_switch":       runtime.GOOS == "linux",
		"os":                           runtime.GOOS,
	}
	bindIPs := normalizeBindIPs(cfg.BindIPAddresses)
	if len(bindIPs) == 0 {
		bindIPs = detectLocalIPs()
	}
	if len(bindIPs) > 0 {
		metadata["bind_ip_addresses"] = bindIPs
	}
	if phpVersions := detectPhpVersions(); len(phpVersions) > 0 {
		metadata["php_versions"] = phpVersions
	}
	if hostname, err := os.Hostname(); err == nil && hostname != "" {
		metadata["hostname"] = hostname
	}
	if release := readOSRelease(); release != nil {
		metadata["os_release"] = release
	}

	if servicePort := parseServiceListenPort(cfg.ServiceListen); servicePort > 0 {
		metadata["agent_service_port"] = servicePort
		metadata["agent_service_scheme"] = "http"
	}
	if runtime.GOOS == "windows" {
		metadata["capabilities"] = windowsCapabilities()
	}
	if ipv6Addrs := getPublicIPv6Addresses(); len(ipv6Addrs) > 0 {
		metadata["ipv6_address"] = ipv6Addrs[0]
		if len(ipv6Addrs) > 1 {
			metadata["ipv6_addresses"] = ipv6Addrs
		}
	}
	if len(metadata) == 0 {
		return nil
	}
	return metadata
}

func windowsCapabilities() []string {
	capabilities := []string{
		"heartbeat",
		"job_polling",
		"windows_full_job_dispatch",
		"windows_native_updates",
		"windows_openssh_sftp",
		"windows_iis_roles",
		"windows_mailenable_mail",
	}
	sort.Strings(capabilities)
	return capabilities
}

func normalizeBindIPs(values []string) []string {
	if len(values) == 0 {
		return nil
	}
	unique := map[string]struct{}{}
	result := make([]string, 0, len(values))
	for _, value := range values {
		trimmed := strings.TrimSpace(value)
		if trimmed == "" {
			continue
		}
		if net.ParseIP(trimmed) == nil {
			continue
		}
		if _, ok := unique[trimmed]; ok {
			continue
		}
		unique[trimmed] = struct{}{}
		result = append(result, trimmed)
	}
	return result
}

func detectLocalIPs() []string {
	interfaces, err := net.Interfaces()
	if err != nil {
		return nil
	}
	unique := map[string]struct{}{}
	results := []string{}
	for _, iface := range interfaces {
		if (iface.Flags & net.FlagUp) == 0 {
			continue
		}
		addrs, addrErr := iface.Addrs()
		if addrErr != nil {
			continue
		}
		for _, addr := range addrs {
			var ip net.IP
			switch value := addr.(type) {
			case *net.IPNet:
				ip = value.IP
			case *net.IPAddr:
				ip = value.IP
			}
			if ip == nil || ip.IsLoopback() || ip.IsLinkLocalUnicast() || ip.IsLinkLocalMulticast() {
				continue
			}
			ip = ip.To4()
			if ip == nil {
				continue
			}
			ipText := ip.String()
			if _, ok := unique[ipText]; ok {
				continue
			}
			unique[ipText] = struct{}{}
			results = append(results, ipText)
		}
	}
	return results
}

func parseServiceListenPort(listen string) int {
	listen = strings.TrimSpace(listen)
	if listen == "" {
		return 0
	}
	_, port, err := net.SplitHostPort(listen)
	if err == nil {
		if parsed, convErr := strconv.Atoi(port); convErr == nil && parsed > 0 && parsed <= 65535 {
			return parsed
		}
		return 0
	}
	if strings.HasPrefix(listen, ":") {
		if parsed, convErr := strconv.Atoi(strings.TrimPrefix(listen, ":")); convErr == nil && parsed > 0 && parsed <= 65535 {
			return parsed
		}
	}
	return 0
}

func readOSRelease() map[string]string {
	file, err := os.Open("/etc/os-release")
	if err != nil {
		return nil
	}
	defer func() {
		_ = file.Close()
	}()

	data := map[string]string{}
	scanner := bufio.NewScanner(file)
	for scanner.Scan() {
		line := strings.TrimSpace(scanner.Text())
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		key, value, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		value = strings.Trim(value, `"'`)
		switch key {
		case "ID", "VERSION_ID", "NAME":
			if value != "" {
				data[strings.ToLower(key)] = value
			}
		}
	}

	if len(data) == 0 {
		return nil
	}
	return data
}

func detectTS6Support() bool {
	if envValue := strings.TrimSpace(os.Getenv("EASYWI_TS6_SUPPORTED")); envValue != "" {
		switch strings.ToLower(envValue) {
		case "1", "true", "yes", "on":
			return true
		default:
			return false
		}
	}

	candidates := []string{
		"/usr/local/bin/ts6server",
		"/usr/bin/ts6server",
		"/opt/teamspeak/ts6/tsserver",
	}
	for _, candidate := range candidates {
		if _, err := os.Stat(candidate); err == nil {
			return true
		}
	}
	return false
}
