package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func sevenDaysPayload() map[string]any {
	return map[string]any{
		"game_key":                        "seven_days_to_die",
		"seven_days_to_die_managed_ports": "true",
		"port_reservations": []any{
			map[string]any{"role": "game", "port": 27021},
			map[string]any{"role": "webdashboard", "port": 27022},
			map[string]any{"role": "telnet", "port": 27023},
		},
	}
}

func TestSevenDaysConfigBindsReservationsAndPreservesOtherSettings(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, sevenDaysConfig)
	original := "<?xml version=\"1.0\"?>\r\n<ServerSettings>\r\n" +
		"<!-- <property name=\"ServerPort\" value=\"12345\"/> -->\r\n" +
		"<property value='26900' name='ServerPort'/>\r\n" +
		"<property name=\"WebDashboardEnabled\" value=\"false\"/>\r\n" +
		"<property name=\"TelnetPort\" value=\"8081\" />\r\n" +
		"<property name=\"TelnetPassword\" value=\"a&amp;b\"/>\r\n" +
		"<property name=\"GameWorld\" value=\"Navezgane\"/>\r\n</ServerSettings>\r\n"
	if err := os.WriteFile(path, []byte(original), 0640); err != nil {
		t.Fatal(err)
	}
	if err := ensureSevenDaysToDiePorts(dir, sevenDaysPayload()); err != nil {
		t.Fatal(err)
	}
	saved, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	want := []string{
		`<property value="27021" name="ServerPort"/>`,
		`<property name="TelnetPort" value="27023"/>`,
		`<property name="WebDashboardPort" value="27022" />`,
		`<!-- <property name="ServerPort" value="12345"/> -->`,
		`<property name="WebDashboardEnabled" value="false"/>`,
		`<property name="TelnetPassword" value="a&amp;b"/>`,
		`<property name="GameWorld" value="Navezgane"/>`,
	}
	for _, value := range want {
		if !strings.Contains(string(saved), value) {
			t.Errorf("configuration missing %s", value)
		}
	}
	first, err := os.Stat(path)
	if err != nil {
		t.Fatal(err)
	}
	if err := ensureSevenDaysToDiePorts(dir, sevenDaysPayload()); err != nil {
		t.Fatal(err)
	}
	second, err := os.Stat(path)
	if err != nil || !os.SameFile(first, second) {
		t.Fatal("an already synchronized config should not be replaced", err)
	}
}

func TestSevenDaysDoesNotWriteWithoutAllReservationsOrOptIn(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, sevenDaysConfig)
	original := `<ServerSettings><property name="ServerPort" value="26900"/></ServerSettings>`
	if err := os.WriteFile(path, []byte(original), 0640); err != nil {
		t.Fatal(err)
	}
	payload := sevenDaysPayload()
	delete(payload, "port_reservations")
	if err := ensureSevenDaysToDiePorts(dir, payload); err == nil {
		t.Fatal("managed starts must not fall back to unallocated ports")
	}
	delete(payload, "seven_days_to_die_managed_ports")
	if err := ensureSevenDaysToDiePorts(dir, payload); err != nil {
		t.Fatal(err)
	}
	saved, err := os.ReadFile(path)
	if err != nil || string(saved) != original {
		t.Fatalf("configuration changed: %s, %v", saved, err)
	}
}

func TestSevenDaysSharedStartupRequiresPrivateSavesAndFourConsecutivePorts(t *testing.T) {
	tests := []struct {
		name        string
		follower    int
		extraConfig string
		wantError   string
	}{
		{name: "valid", follower: 27024},
		{name: "undeclared follower", wantError: "four consecutive ports"},
		{name: "wrong follower", follower: 27025, wantError: "four consecutive ports"},
		{name: "external saves", follower: 27024, extraConfig: `<property name="SaveGameFolder" value="/srv/shared-saves"/>`, wantError: "SaveGameFolder"},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			dir := t.TempDir()
			path := filepath.Join(dir, sevenDaysConfig)
			original := `<ServerSettings><property name="SandboxCode" value=""/>` + tt.extraConfig + `</ServerSettings>`
			if err := os.WriteFile(path, []byte(original), 0o640); err != nil {
				t.Fatal(err)
			}
			payload := sevenDaysPayload()
			payload["game_depot_cache"] = map[string]any{"require_reflink": true}
			if tt.follower != 0 {
				reservations, ok := payload["port_reservations"].([]any)
				if !ok {
					t.Fatal("invalid fixture port reservations")
				}
				payload["port_reservations"] = append(reservations, map[string]any{"role": "game_follower", "port": tt.follower})
			}
			result := ensureSevenDaysToDiePorts(dir, payload)
			saved, err := os.ReadFile(path)
			if err != nil {
				t.Fatal(err)
			}
			if tt.wantError != "" {
				if result == nil || !strings.Contains(result.Error(), tt.wantError) || string(saved) != original {
					t.Fatalf("expected %q and unchanged configuration, got %v and %s", tt.wantError, result, saved)
				}
				return
			}
			if result != nil {
				t.Fatal(result)
			}
			for _, port := range []string{`"ServerPort" value="27021"`, `"WebDashboardPort" value="27022"`, `"TelnetPort" value="27023"`} {
				if !strings.Contains(string(saved), port) {
					t.Errorf("configuration missing %s", port)
				}
			}
		})
	}
}
