package main

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"easywi/agent/internal/fileapi"
	"easywi/agent/internal/jobs"
	"easywi/agent/internal/liveconsole"
)

type nopReadCloser struct{ io.Reader }

func (n nopReadCloser) Close() error { return nil }

func TestLiveConsoleJournalViewersShareOneInstanceReader(t *testing.T) {
	m := newConsoleSessionManager(time.Minute)
	var starts atomic.Int32
	m.start = func(ctx context.Context, unit string) (*startedJournalStream, error) {
		if unit != "gs-213" {
			t.Errorf("unexpected console unit %q", unit)
		}
		starts.Add(1)
		r, w := io.Pipe()
		stop := context.AfterFunc(ctx, func() { _ = w.Close() })
		go func() { _, _ = io.WriteString(w, "starting the game\n") }()
		return &startedJournalStream{
			stdout: r, stderr: io.NopCloser(strings.NewReader("")),
			wait: func() error { stop(); return r.Close() },
		}, nil
	}
	defer m.stopAll()
	open := func() (net.Conn, *json.Decoder) {
		t.Helper()
		conn, err := m.openOutput(t.Context(), "213")
		if err != nil {
			t.Fatal(err)
		}
		t.Cleanup(func() { _ = conn.Close() })
		_ = conn.SetDeadline(time.Now().Add(2 * time.Second))
		if err := json.NewEncoder(conn).Encode(liveconsole.Resume{}); err != nil {
			t.Fatal(err)
		}
		return conn, json.NewDecoder(conn)
	}
	first, a := open()
	second, b := open()
	defer func() { _ = first.Close(); _ = second.Close() }()

	var sessions []string
	for _, dec := range []*json.Decoder{a, b} {
		var hello liveconsole.Frame
		if err := dec.Decode(&hello); err != nil || hello.Instance != "213" || hello.Status != "connected" {
			t.Fatalf("unexpected console handshake: %+v (%v)", hello, err)
		}
		sessions = append(sessions, hello.Session)
		for {
			var f liveconsole.Frame
			if err := dec.Decode(&f); err != nil {
				t.Fatal(err)
			}
			if string(f.Data) == "starting the game\n" {
				break
			}
		}
	}
	if starts.Load() != 1 || sessions[0] != sessions[1] {
		t.Fatalf("journal started %d times, sessions %v", starts.Load(), sessions)
	}
}

func TestConsoleCursorNoDuplicatesAcrossReconnect(t *testing.T) {
	s := &consoleSession{sessionID: "sess1", buffer: []consoleLine{{ID: 1, Stream: "journal", Text: "one"}, {ID: 2, Stream: "journal", Text: "two"}}, running: true}
	first := s.snapshotAfterCursor("")
	if len(first.lines) != 2 {
		t.Fatalf("expected 2 lines, got %d", len(first.lines))
	}
	second := s.snapshotAfterCursor(first.cursor)
	if len(second.lines) != 0 {
		t.Fatalf("expected no duplicate lines, got %d", len(second.lines))
	}

	// Reconnect keeps session cursor semantics: no duplicates across polls.
	s.mu.Lock()
	s.restarts = 1
	s.nextID = 2
	s.buffer = append(s.buffer, consoleLine{ID: 3, Stream: "journal", Text: "three"})
	s.mu.Unlock()
	third := s.snapshotAfterCursor(first.cursor)
	if len(third.lines) != 1 {
		t.Fatalf("expected one new line after reconnect, got %d", len(third.lines))
	}
	if text, _ := third.lines[0]["text"].(string); text != "three" {
		t.Fatalf("expected newest line, got %q", text)
	}
}

func TestJournalReconnectEmitsSingleMetaEvent(t *testing.T) {
	origStart := startJournalStream
	t.Cleanup(func() { startJournalStream = origStart })

	runs := 0
	startJournalStream = func(ctx context.Context, unitName string) (*startedJournalStream, error) {
		runs++
		if runs > 2 {
			<-ctx.Done()
			return nil, ctx.Err()
		}
		content := "line-a\n"
		if runs == 2 {
			content = "line-b\n"
		}
		return &startedJournalStream{
			stdout: nopReadCloser{strings.NewReader(content)},
			stderr: nopReadCloser{strings.NewReader("")},
			wait:   func() error { return fmt.Errorf("exit") },
		}, nil
	}

	s := &consoleSession{instanceID: "1", unitName: "gs-1", buffer: make([]consoleLine, 0, 10), sessionID: "sess1", done: make(chan struct{})}
	s.ctx, s.cancel = context.WithCancel(context.Background())
	go s.run()
	t.Cleanup(func() {
		s.cancel()
		<-s.done
	})
	time.Sleep(2300 * time.Millisecond)
	s.cancel()
	<-s.done

	metaCount := 0
	reconnectCount := 0
	for _, line := range s.snapshotAfterCursor("").lines {
		if line["stream"] != "meta" {
			continue
		}
		metaCount++
		if line["text"] == "reconnected" {
			reconnectCount++
		}
	}
	if metaCount < 2 {
		t.Fatalf("expected at least connected+reconnected meta, got %d", metaCount)
	}
	if reconnectCount != 1 {
		t.Fatalf("expected exactly one reconnect meta event, got %d", reconnectCount)
	}
}

func TestConsoleCancellationWaitsForTheExistingJournalWaiter(t *testing.T) {
	originalStart := startJournalStream
	t.Cleanup(func() { startJournalStream = originalStart })
	waitStarted := make(chan struct{})
	finishWait := make(chan struct{})
	var calls atomic.Int32
	startJournalStream = func(context.Context, string) (*startedJournalStream, error) {
		return &startedJournalStream{
			stdout: nopReadCloser{strings.NewReader("")},
			stderr: nopReadCloser{strings.NewReader("")},
			wait: func() error {
				if calls.Add(1) == 1 {
					close(waitStarted)
					<-finishWait
				}
				return nil
			},
		}, nil
	}

	session := &consoleSession{unitName: "gs-1", done: make(chan struct{})}
	session.ctx, session.cancel = context.WithCancel(context.Background())
	defer session.cancel()
	go session.run()
	select {
	case <-waitStarted:
	case <-time.After(time.Second):
		close(finishWait)
		t.Fatal("journal waiter did not start")
	}
	session.cancel()
	select {
	case <-session.done:
		t.Error("session closed before its journal waiter finished")
	case <-time.After(50 * time.Millisecond):
	}
	close(finishWait)
	select {
	case <-session.done:
	case <-time.After(time.Second):
		t.Fatal("session did not close when its journal waiter finished")
	}
	if got := calls.Load(); got != 1 {
		t.Fatalf("journal process was waited on %d times", got)
	}
}

func TestConsoleCommandRedaction(t *testing.T) {
	cases := []string{
		"set password hunter2",
		"auth token abc123",
		"set api_key zzz",
		"my SECRET value",
	}
	for _, c := range cases {
		if got := redactCommandForMeta(c); got != "[redacted-command]" {
			t.Fatalf("expected redaction for %q, got %q", c, got)
		}
	}
	if got := redactCommandForMeta("say hello"); got != "say hello" {
		t.Fatalf("did not expect redaction, got %q", got)
	}
}

func TestConsoleCommandRateLimit(t *testing.T) {
	origWrite := writeConsoleCommand
	defer func() { writeConsoleCommand = origWrite }()
	writeConsoleCommand = func(socketPath, command string) error { return fmt.Errorf("permission denied") }

	httpConsoleRateLimiter = newTokenBucketLimiter(1, 3*time.Second)
	req1 := httptest.NewRequest(http.MethodPost, "/v1/instances/7/console/command", strings.NewReader(`{"command":"status"}`))
	req1.Header.Set("Content-Type", "application/json")
	req1.Header.Set("x-customer-id", "1")
	w1 := httptest.NewRecorder()
	handled := handleInstanceConsoleHTTP(w1, req1, "7")
	if !handled {
		t.Fatal("expected route to be handled")
	}

	req2 := httptest.NewRequest(http.MethodPost, "/v1/instances/7/console/command", strings.NewReader(`{"command":"status"}`))
	req2.Header.Set("Content-Type", "application/json")
	req2.Header.Set("x-customer-id", "1")
	w2 := httptest.NewRecorder()
	_ = handleInstanceConsoleHTTP(w2, req2, "7")
	if w2.Code != 429 {
		t.Fatalf("expected 429, got %d", w2.Code)
	}
	var payload map[string]any
	if err := json.Unmarshal(w2.Body.Bytes(), &payload); err != nil {
		t.Fatalf("decode: %v", err)
	}
	if payload["error_code"] != "RATE_LIMITED" {
		t.Fatalf("expected RATE_LIMITED, got %v", payload["error_code"])
	}
}

func TestConsoleHealthWithoutJournalctlReturnsOkEnvelopeWithRequestID(t *testing.T) {
	origLookup := lookupCommand
	defer func() { lookupCommand = origLookup }()
	lookupCommand = func(file string) (string, error) { return "", fmt.Errorf("missing") }

	req := httptest.NewRequest(http.MethodGet, "/v1/instances/5/console/health", nil)
	req.Header.Set("X-Request-ID", "req-123")
	req.Header.Set("X-Correlation-ID", "corr-123")
	w := httptest.NewRecorder()
	_ = handleInstanceConsoleHTTP(w, req, "5")

	var payload map[string]any
	if err := json.Unmarshal(w.Body.Bytes(), &payload); err != nil {
		t.Fatalf("decode: %v", err)
	}
	if ok, _ := payload["ok"].(bool); !ok {
		t.Fatalf("expected ok=true, got %v", payload["ok"])
	}
	data, _ := payload["data"].(map[string]any)
	if journalAvailable, _ := data["journal_available"].(bool); journalAvailable {
		t.Fatalf("expected journal_available=false, got %v", data["journal_available"])
	}
	if payload["request_id"] != "req-123" {
		t.Fatalf("expected request id req-123, got %v", payload["request_id"])
	}
	if data["correlation_id"] != "corr-123" {
		t.Fatalf("expected correlation id corr-123, got %v", data["correlation_id"])
	}
}

func TestConsoleSnapshotTracksDroppedLinesAndOffsetResume(t *testing.T) {
	s := &consoleSession{sessionID: "sess1", buffer: make([]consoleLine, 0, 1005), running: true}
	for i := 0; i < 1100; i++ {
		s.appendLine("journal", fmt.Sprintf("line-%d", i), "")
	}
	snap := s.snapshotAfterCursor("950")
	if snap.droppedLines == 0 {
		t.Fatalf("expected dropped lines to be tracked")
	}
	if snap.lastOffset <= 0 {
		t.Fatalf("expected last offset to be set, got %d", snap.lastOffset)
	}
	for _, line := range snap.lines {
		id, _ := line["id"].(int64)
		if id <= 950 {
			t.Fatalf("expected resumed snapshot to skip old lines, got id=%d", id)
		}
	}
}

func TestConsoleLogsSupportsLastOffsetQuery(t *testing.T) {
	origLookup := lookupCommand
	t.Cleanup(func() { lookupCommand = origLookup })
	lookupCommand = func(file string) (string, error) { return "/usr/bin/journalctl", nil }

	origStart := startJournalStream
	t.Cleanup(func() { startJournalStream = origStart })
	startJournalStream = func(ctx context.Context, unitName string) (*startedJournalStream, error) {
		<-ctx.Done()
		return nil, ctx.Err()
	}

	globalConsoleSessions = newConsoleSessionManager(2 * time.Minute)
	t.Cleanup(func() { globalConsoleSessions.stopAll() })

	instanceID := "8"
	s := globalConsoleSessions.getOrCreate(instanceID, resolveInstanceUnitName(instanceID))
	s.appendLine("journal", "one", "")
	s.appendLine("journal", "two", "")

	req := httptest.NewRequest(http.MethodGet, "/v1/instances/8/console/logs?last_offset=1", nil)
	w := httptest.NewRecorder()
	_ = handleInstanceConsoleHTTP(w, req, instanceID)

	var payload map[string]any
	if err := json.Unmarshal(w.Body.Bytes(), &payload); err != nil {
		t.Fatalf("decode: %v", err)
	}
	data, _ := payload["data"].(map[string]any)
	lines, _ := data["lines"].([]any)
	if len(lines) != 1 {
		t.Fatalf("expected one resumed line, got %d", len(lines))
	}
	meta, _ := data["meta"].(map[string]any)
	if _, ok := meta["dropped_lines"]; !ok {
		t.Fatalf("expected dropped_lines metric in meta")
	}
}

func TestConsoleHTTPSubroutesRequireAndAcceptHMAC(t *testing.T) {
	cfg := fileapi.Config{AgentID: "agent-1", Secret: "shared-secret", MaxSkew: 5 * time.Minute}
	handler := withInstanceSubRouteAuth(cfg, http.HandlerFunc(handleInstanceQueryHTTP))

	unsigned := httptest.NewRequest(http.MethodGet, "/v1/instances/8/console/logs", nil)
	unsignedRecorder := httptest.NewRecorder()
	handler.ServeHTTP(unsignedRecorder, unsigned)
	if unsignedRecorder.Code != http.StatusUnauthorized {
		t.Fatalf("expected unsigned request to return 401, got %d", unsignedRecorder.Code)
	}

	origLookup := lookupCommand
	defer func() { lookupCommand = origLookup }()
	lookupCommand = func(file string) (string, error) { return "", fmt.Errorf("missing") }

	signed := httptest.NewRequest(http.MethodGet, "/v1/instances/8/console/logs?cursor=abc", nil)
	signConsoleTestRequest(signed, "agent-1", "7", "shared-secret")
	signedRecorder := httptest.NewRecorder()
	handler.ServeHTTP(signedRecorder, signed)
	if signedRecorder.Code != http.StatusOK {
		t.Fatalf("expected signed request to return 200, got %d body=%s", signedRecorder.Code, signedRecorder.Body.String())
	}
}

func TestConsoleCommandSubrouteAcceptsHMAC(t *testing.T) {
	origWrite := writeConsoleCommand
	defer func() { writeConsoleCommand = origWrite }()
	writeConsoleCommand = func(socketPath, command string) error { return nil }
	globalConsoleSessions = newConsoleSessionManager(2 * time.Minute)
	t.Cleanup(func() { globalConsoleSessions.stopAll() })

	cfg := fileapi.Config{AgentID: "agent-1", Secret: "shared-secret", MaxSkew: 5 * time.Minute}
	handler := withInstanceSubRouteAuth(cfg, http.HandlerFunc(handleInstanceQueryHTTP))
	req := httptest.NewRequest(http.MethodPost, "/v1/instances/7/console/command", strings.NewReader(`{"command":"status"}`))
	req.Header.Set("Content-Type", "application/json")
	signConsoleTestRequest(req, "agent-1", "7", "shared-secret")
	w := httptest.NewRecorder()
	handler.ServeHTTP(w, req)
	if w.Code != http.StatusOK && w.Code != http.StatusConflict {
		t.Fatalf("expected authenticated command request to reach handler, got %d body=%s", w.Code, w.Body.String())
	}
}

func signConsoleTestRequest(req *http.Request, agentID, customerID, secret string) {
	ts := time.Now().UTC().Format(time.RFC3339)
	body := readAndRestoreTestBody(req)
	bodySum := sha256.Sum256(body)
	bodyHash := hex.EncodeToString(bodySum[:])
	payload := fmt.Sprintf("%s\n%s\n%s\n%s\n%s\n%s", agentID, customerID, req.Method, req.URL.RequestURI(), ts, bodyHash)
	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write([]byte(payload))
	req.Header.Set("X-Agent-ID", agentID)
	req.Header.Set("X-Customer-ID", customerID)
	req.Header.Set("X-Timestamp", ts)
	req.Header.Set("X-Content-SHA256", bodyHash)
	req.Header.Set("X-Signature", hex.EncodeToString(mac.Sum(nil)))
}

func readAndRestoreTestBody(req *http.Request) []byte {
	if req.Body == nil {
		return nil
	}
	body, _ := io.ReadAll(req.Body)
	_ = req.Body.Close()
	req.Body = io.NopCloser(bytes.NewReader(body))
	return body
}

func TestInstallJobLogsAreMirroredToConsoleSession(t *testing.T) {
	instanceRuntimeDir = t.TempDir()
	t.Cleanup(func() { instanceRuntimeDir = "/run/easywi/instances" })
	globalConsoleSessions = newConsoleSessionManager(2 * time.Minute)
	t.Cleanup(func() { globalConsoleSessions.stopAll() })

	sender := withConsoleLogMirroring(jobs.Job{ID: "job-1", Type: "instance.reinstall", Payload: map[string]any{"instance_id": "12"}}, nil)
	sender.Send("job-1", []string{"install line", "ERROR install failed"}, nil)

	req := httptest.NewRequest(http.MethodGet, "/v1/instances/12/console/logs", nil)
	w := httptest.NewRecorder()
	_ = handleInstanceConsoleHTTP(w, req, "12")
	if w.Code != http.StatusOK {
		t.Fatalf("expected 200, got %d", w.Code)
	}
	body := w.Body.String()
	if !strings.Contains(body, "install line") || !strings.Contains(body, "ERROR install failed") {
		t.Fatalf("expected install logs in console response, got %s", body)
	}
}

func TestInstallJobLogsArePersistedToConsoleLogFile(t *testing.T) {
	instanceRuntimeDir = t.TempDir()
	t.Cleanup(func() { instanceRuntimeDir = "/run/easywi/instances" })
	globalConsoleSessions = newConsoleSessionManager(2 * time.Minute)
	t.Cleanup(func() { globalConsoleSessions.stopAll() })

	sender := withConsoleLogMirroring(jobs.Job{ID: "job-2", Type: "sniper.install", Payload: map[string]any{"instance_id": "13"}}, nil)
	sender.Send("job-2", []string{"stdout: downloading", "[stderr] waiting for input"}, nil)
	globalConsoleSessions.stopAll()
	globalConsoleSessions = newConsoleSessionManager(2 * time.Minute)

	req := httptest.NewRequest(http.MethodGet, "/v1/instances/13/console/logs", nil)
	w := httptest.NewRecorder()
	for attempt := 0; attempt < 10; attempt++ {
		w = httptest.NewRecorder()
		_ = handleInstanceConsoleHTTP(w, req, "13")
		if strings.Contains(w.Body.String(), "stdout: downloading") {
			break
		}
		time.Sleep(20 * time.Millisecond)
	}
	if w.Code != http.StatusOK {
		t.Fatalf("expected 200, got %d", w.Code)
	}
	body := w.Body.String()
	if !strings.Contains(body, "stdout: downloading") || !strings.Contains(body, "[stderr] waiting for input") {
		t.Fatalf("expected persisted install logs in console response, got %s", body)
	}
}
