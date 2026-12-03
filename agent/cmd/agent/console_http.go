package main

import (
	"bufio"
	"context"
	"crypto/rand"
	"encoding/hex"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"sync"
	"time"

	"easywi/agent/internal/liveconsole"
)

type consoleLine struct {
	ID     int64  `json:"id"`
	TS     string `json:"ts"`
	Stream string `json:"stream"`
	Text   string `json:"text"`
	Level  string `json:"level,omitempty"`
}

type consoleSnapshot struct {
	cursor       string
	lines        []map[string]any
	running      bool
	restarted    bool
	restarts     int
	sessionID    string
	droppedLines int64
	bytesPerSec  int64
	lastOffset   int64
}

type consoleSession struct {
	instanceID string
	unitName   string
	ctx        context.Context
	cancel     context.CancelFunc
	done       chan struct{}
	start      func(context.Context, string) (*startedJournalStream, error)

	mu           sync.Mutex
	output       *liveconsole.Hub
	viewers      int
	buffer       []consoleLine
	bufferBytes  int
	nextID       int64
	lastAccess   time.Time
	restarts     int
	running      bool
	sessionID    string
	droppedLines int64
	windowBytes  int64
	windowAt     time.Time
	bytesPerSec  int64
}

type consoleSessionManager struct {
	mu       sync.Mutex
	sessions map[string]*consoleSession
	ttl      time.Duration
	start    func(context.Context, string) (*startedJournalStream, error)
}

type startedJournalStream struct {
	stdout io.ReadCloser
	stderr io.ReadCloser
	wait   func() error
}

var globalConsoleSessions = newConsoleSessionManager(2 * time.Minute)
var liveConsoleJournalSessions = &consoleSessionManager{
	sessions: make(map[string]*consoleSession),
	ttl:      2 * time.Minute,
	start:    startSystemdConsoleJournal,
}
var httpConsoleRateLimiter = newTokenBucketLimiter(5, 3*time.Second)
var lookupCommand = exec.LookPath
var writeConsoleCommand = writeConsoleCommandToSocket
var startJournalStream = func(ctx context.Context, unitName string) (*startedJournalStream, error) {
	// Prefer the per-instance console log file written by the agent wrapper.
	// This works on every environment (Plesk, Fastpanel, AApanel, Standalone)
	// as long as game servers are started through the agent wrapper binary.
	// journalctl is used as a fallback only when no log file is present.
	instanceID := strings.TrimPrefix(unitName, "gs-")
	logPath := consoleLogFilePath(instanceID)
	if logPath != "" {
		if _, err := os.Stat(logPath); err == nil {
			return startLogFileStream(ctx, logPath)
		}
	}

	return startSystemdConsoleJournal(ctx, unitName)
}

func startSystemdConsoleJournal(ctx context.Context, unitName string) (*startedJournalStream, error) {
	cmd := exec.CommandContext(ctx, "journalctl", "-u", unitName, "-f", "-n", "200", "-o", "short-iso", "--no-pager")
	stdout, err := cmd.StdoutPipe()
	if err != nil {
		return nil, err
	}
	stderr, err := cmd.StderrPipe()
	if err != nil {
		return nil, err
	}
	if err := cmd.Start(); err != nil {
		return nil, err
	}
	return &startedJournalStream{stdout: stdout, stderr: stderr, wait: cmd.Wait}, nil
}

func openLiveConsoleJournal(ctx context.Context, instanceID string) (net.Conn, error) {
	if _, err := lookupCommand("journalctl"); err != nil {
		return nil, err
	}
	return liveConsoleJournalSessions.openOutput(ctx, instanceID)
}

func newConsoleSessionManager(ttl time.Duration) *consoleSessionManager {
	return &consoleSessionManager{sessions: map[string]*consoleSession{}, ttl: ttl}
}

func (m *consoleSessionManager) openOutput(ctx context.Context, instanceID string) (net.Conn, error) {
	s := m.getOrCreate(instanceID, resolveInstanceUnitName(instanceID))
	if s == nil {
		return nil, fmt.Errorf("console journal reader capacity reached")
	}
	s.mu.Lock()
	if s.output == nil {
		s.output = liveconsole.NewInstanceHub(instanceID)
		for _, line := range s.buffer {
			s.output.Publish([]byte(line.Text + "\n"))
		}
	}
	s.viewers++
	output := s.output
	s.mu.Unlock()
	return output.OpenOutput(ctx, func() {
		s.mu.Lock()
		defer s.mu.Unlock()
		s.viewers--
		s.lastAccess = time.Now()
	}), nil
}

func newConsoleSessionID() string {
	raw := make([]byte, 8)
	if _, err := rand.Read(raw); err == nil {
		return hex.EncodeToString(raw)
	}
	return strconv.FormatInt(time.Now().UnixNano(), 16)
}

func resolveInstanceUnitName(instanceID string) string {
	instanceID = strings.TrimSpace(instanceID)
	if instanceID == "" {
		return ""
	}
	return fmt.Sprintf("gs-%s", instanceID)
}

func (m *consoleSessionManager) getOrCreate(instanceID, unitName string) *consoleSession {
	key := instanceID + ":" + unitName
	m.mu.Lock()
	defer m.mu.Unlock()
	if s, ok := m.sessions[key]; ok {
		s.mu.Lock()
		s.lastAccess = time.Now()
		s.mu.Unlock()
		return s
	}
	if len(m.sessions) >= 128 {
		return nil
	}
	ctx, cancel := context.WithCancel(context.Background())
	s := &consoleSession{
		instanceID: instanceID,
		unitName:   unitName,
		ctx:        ctx,
		cancel:     cancel,
		done:       make(chan struct{}),
		start:      m.start,
		buffer:     make([]consoleLine, 0, 400),
		lastAccess: time.Now(),
		sessionID:  newConsoleSessionID(),
		windowAt:   time.Now(),
	}
	m.sessions[key] = s
	go s.run()
	go m.cleanupLoop(key, s)
	return s
}

func (m *consoleSessionManager) stopAll() {
	m.mu.Lock()
	sessions := make([]*consoleSession, 0, len(m.sessions))
	for key, s := range m.sessions {
		sessions = append(sessions, s)
		delete(m.sessions, key)
	}
	m.mu.Unlock()
	for _, s := range sessions {
		s.cancel()
	}
	for _, s := range sessions {
		if s.done != nil {
			<-s.done
		}
	}
}

func (m *consoleSessionManager) cleanupLoop(key string, s *consoleSession) {
	t := time.NewTicker(5 * time.Second)
	defer t.Stop()
	for {
		select {
		case <-s.ctx.Done():
			return
		case <-t.C:
		}
		m.mu.Lock()
		s.mu.Lock()
		expired := s.viewers == 0 && time.Since(s.lastAccess) > m.ttl
		if expired {
			if m.sessions[key] == s {
				delete(m.sessions, key)
			}
			s.cancel()
		}
		s.mu.Unlock()
		m.mu.Unlock()
		if expired {
			return
		}
	}
}

func (s *consoleSession) appendLine(stream, text, level string) {
	text = strings.TrimSpace(text)
	if text == "" {
		return
	}
	// Never emit legacy header spam as normal output.
	if stream == "journal" && strings.HasPrefix(text, "--- journalctl ") {
		return
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	now := time.Now()
	if len(text) > 16*1024 {
		text = strings.ToValidUTF8(text[:16*1024], "�")
	}
	s.nextID++
	s.windowBytes += int64(len(text))
	if now.Sub(s.windowAt) >= time.Second {
		s.bytesPerSec = s.windowBytes
		s.windowBytes = 0
		s.windowAt = now
	}
	s.buffer = append(s.buffer, consoleLine{ID: s.nextID, TS: now.UTC().Format(time.RFC3339), Stream: stream, Text: text, Level: level})
	if s.output != nil {
		s.output.Publish([]byte(text + "\n"))
	}
	s.bufferBytes += len(text)
	for len(s.buffer) > 1000 || s.bufferBytes > 256*1024 {
		s.bufferBytes -= len(s.buffer[0].Text)
		s.buffer[0] = consoleLine{}
		s.buffer = s.buffer[1:]
		s.droppedLines++
	}

}

func (s *consoleSession) snapshotAfterCursor(cursorRaw string) consoleSnapshot {
	s.mu.Lock()
	defer s.mu.Unlock()
	cursorID := parseCursor(cursorRaw, s.sessionID)
	lines := make([]map[string]any, 0, 200)
	lastID := cursorID
	for _, line := range s.buffer {
		if line.ID <= cursorID {
			continue
		}
		lastID = line.ID
		lines = append(lines, map[string]any{"id": line.ID, "ts": line.TS, "stream": line.Stream, "text": line.Text, "level": line.Level})
	}
	if cursorID == 0 && len(lines) > 200 {
		lines = lines[len(lines)-200:]
		if len(lines) > 0 {
			if value, ok := lines[len(lines)-1]["id"].(int64); ok {
				lastID = value
			}
		}
	}
	return consoleSnapshot{
		cursor:       makeCursor(s.sessionID, lastID),
		lines:        lines,
		running:      s.running,
		restarted:    s.restarts > 0,
		restarts:     s.restarts,
		sessionID:    s.sessionID,
		droppedLines: s.droppedLines,
		bytesPerSec:  s.bytesPerSec,
		lastOffset:   lastID,
	}
}

func (s *consoleSession) run() {
	if s.done != nil {
		defer close(s.done)
	}
	defer func() {
		s.mu.Lock()
		defer s.mu.Unlock()
		if s.output != nil {
			s.output.Close()
		}
	}()
	start := s.start
	if start == nil {
		start = startJournalStream
	}
	backoff := time.Second
	for {
		select {
		case <-s.ctx.Done():
			return
		default:
		}

		s.mu.Lock()
		s.running = true
		s.mu.Unlock()

		stream, err := start(s.ctx, s.unitName)
		if err != nil {
			s.appendLine("meta", "journal start failed", "error")
			s.mu.Lock()
			s.running = false
			s.mu.Unlock()
			select {
			case <-time.After(backoff):
				if backoff < 10*time.Second {
					backoff *= 2
				}
				continue
			case <-s.ctx.Done():
				return
			}
		}

		s.mu.Lock()
		restarts := s.restarts
		s.mu.Unlock()
		if restarts == 0 {
			s.appendLine("meta", fmt.Sprintf("connected (%s)", s.unitName), "info")
		} else {
			s.appendLine("meta", "reconnected", "info")
		}
		backoff = time.Second

		done := make(chan struct{})
		var readers sync.WaitGroup
		readers.Go(func() { scanConsoleReader(stream.stdout, s) })
		readers.Go(func() { scanConsoleReader(stream.stderr, s) })
		go func() {
			readers.Wait()
			_ = stream.wait()
			close(done)
		}()

		select {
		case <-done:
			s.mu.Lock()
			s.restarts++
			s.running = false
			s.mu.Unlock()
			select {
			case <-time.After(backoff):
				if backoff < 10*time.Second {
					backoff *= 2
				}
				continue
			case <-s.ctx.Done():
				return
			}
		case <-s.ctx.Done():
			<-done
			return
		}
	}
}

func scanConsoleReader(r io.Reader, s *consoleSession) {
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 0, 64*1024), 1024*1024)
	sc.Split(splitLogLines)
	for sc.Scan() {
		line := strings.TrimSpace(sc.Text())
		if line == "" {
			continue
		}
		s.appendLine("journal", line, "")
	}
}

func parseCursor(raw, expectedSessionID string) int64 {
	raw = strings.TrimSpace(raw)
	if raw == "" {
		return 0
	}
	if id, err := strconv.ParseInt(raw, 10, 64); err == nil {
		if id < 0 {
			return 0
		}
		return id
	}
	parts := strings.Split(raw, ":")
	if len(parts) != 2 {
		return 0
	}
	if expectedSessionID != "" && parts[0] != expectedSessionID {
		return 0
	}
	id, err := strconv.ParseInt(parts[1], 10, 64)
	if err != nil || id < 0 {
		return 0
	}
	return id
}

func makeCursor(sessionID string, id int64) string {
	return sessionID + ":" + strconv.FormatInt(id, 10)
}

func handleInstanceConsoleHTTP(w http.ResponseWriter, r *http.Request, instanceID string) bool {
	base := "/v1/instances/" + strings.TrimSpace(instanceID) + "/console/"
	if !strings.HasPrefix(r.URL.Path, base) {
		return false
	}
	requestID := strings.TrimSpace(r.Header.Get("X-Request-ID"))
	correlationID := strings.TrimSpace(r.Header.Get("X-Correlation-ID"))
	if correlationID == "" {
		correlationID = requestID
	}
	action := strings.Trim(strings.TrimPrefix(r.URL.Path, base), "/ ")
	unit := resolveInstanceUnitName(instanceID)
	if unit == "" {
		writeAccessEnvelope(w, 400, accessEnvelope{OK: false, ErrorCode: "INVALID_INPUT", Message: "invalid instance id", RequestID: requestID})
		return true
	}

	switch action {
	case "logs":
		if r.Method != http.MethodGet {
			writeAccessEnvelope(w, 405, accessEnvelope{OK: false, ErrorCode: "INVALID_INPUT", Message: "method not allowed", RequestID: requestID})
			return true
		}
		// Determine which console source is available:
		//   1. Per-instance log file (created by the agent wrapper – works everywhere)
		//   2. journalctl (systemd environments only)
		// Only return "unavailable" when neither source is accessible.
		logFilePath := consoleLogFilePath(instanceID)
		logFileAvail := logFilePath != ""
		if logFileAvail {
			if _, err := os.Stat(logFilePath); err != nil {
				logFileAvail = false
			}
		}
		journalAvail := true
		if _, err := lookupCommand("journalctl"); err != nil {
			journalAvail = false
		}
		if !logFileAvail && !journalAvail {
			writeAccessEnvelope(w, 200, accessEnvelope{OK: true, RequestID: requestID, Data: map[string]any{
				"cursor": "",
				"lines":  []any{},
				"meta": map[string]any{
					"unit":               unit,
					"state":              "unavailable",
					"journal_available":  false,
					"log_file_available": false,
					"correlation_id":     correlationID,
				},
			}})
			return true
		}
		s := globalConsoleSessions.getOrCreate(instanceID, unit)
		if s == nil {
			writeAccessEnvelope(w, 503, accessEnvelope{OK: false, ErrorCode: "CONSOLE_CAPACITY", Message: "console reader capacity reached", RequestID: requestID})
			return true
		}
		resume := strings.TrimSpace(r.URL.Query().Get("cursor"))
		if resume == "" {
			resume = strings.TrimSpace(r.URL.Query().Get("last_offset"))
		}
		snapshot := s.snapshotAfterCursor(resume)
		writeAccessEnvelope(w, 200, accessEnvelope{OK: true, RequestID: requestID, Data: map[string]any{
			"cursor": snapshot.cursor,
			"lines":  snapshot.lines,
			"meta": map[string]any{
				"unit":               unit,
				"state":              map[bool]string{true: "connected", false: "restarting"}[snapshot.running],
				"restarted":          snapshot.restarted,
				"correlation_id":     correlationID,
				"dropped_lines":      snapshot.droppedLines,
				"bytes_per_sec":      snapshot.bytesPerSec,
				"last_offset":        snapshot.lastOffset,
				"journal_available":  journalAvail || logFileAvail,
				"log_file_available": logFileAvail,
				"log_file_path":      logFilePath,
			},
		}})
		return true
	case "health":
		if r.Method != http.MethodGet {
			writeAccessEnvelope(w, 405, accessEnvelope{OK: false, ErrorCode: "INVALID_INPUT", Message: "method not allowed", RequestID: requestID})
			return true
		}
		logFilePath := consoleLogFilePath(instanceID)
		logFileAvail := logFilePath != ""
		if logFileAvail {
			if _, err := os.Stat(logFilePath); err != nil {
				logFileAvail = false
			}
		}
		journalAvail := true
		if _, err := lookupCommand("journalctl"); err != nil {
			journalAvail = false
		}
		socketPath := systemdConsoleSocketPath(instanceID)
		sockExists := false
		if socketPath != "" {
			if st, err := os.Stat(socketPath); err == nil {
				sockExists = st.Mode()&os.ModeSocket != 0
			}
		}
		if !logFileAvail && !journalAvail {
			writeAccessEnvelope(w, 200, accessEnvelope{OK: true, RequestID: requestID, Data: map[string]any{
				"unit_name":          unit,
				"unit_active_state":  "inactive",
				"socket_path":        socketPath,
				"socket_exists":      sockExists,
				"journal_available":  false,
				"log_file_available": false,
				"journal_session":    map[string]any{"connected": false, "restarts": 0, "session_id": ""},
				"correlation_id":     correlationID,
			}})
			return true
		}
		s := globalConsoleSessions.getOrCreate(instanceID, unit)
		if s == nil {
			writeAccessEnvelope(w, 503, accessEnvelope{OK: false, ErrorCode: "CONSOLE_CAPACITY", Message: "console reader capacity reached", RequestID: requestID})
			return true
		}
		snapshot := s.snapshotAfterCursor("")
		writeAccessEnvelope(w, 200, accessEnvelope{OK: true, RequestID: requestID, Data: map[string]any{
			"unit_name":          unit,
			"unit_active_state":  map[bool]string{true: "active", false: "inactive"}[snapshot.running],
			"socket_path":        socketPath,
			"socket_exists":      sockExists,
			"journal_available":  journalAvail || logFileAvail,
			"log_file_available": logFileAvail,
			"log_file_path":      logFilePath,
			"journal_session":    map[string]any{"connected": snapshot.running, "restarts": snapshot.restarts, "session_id": snapshot.sessionID, "dropped_lines": snapshot.droppedLines, "bytes_per_sec": snapshot.bytesPerSec, "last_offset": snapshot.lastOffset},
			"correlation_id":     correlationID,
		}})
		return true
	case "command":
		if r.Method != http.MethodPost {
			writeAccessEnvelope(w, 405, accessEnvelope{OK: false, ErrorCode: "INVALID_INPUT", Message: "method not allowed", RequestID: requestID})
			return true
		}
		payload := parseQueryHTTPPayload(r)
		command, err := sanitizeConsoleCommand(payload["command"])
		if err != nil {
			writeAccessEnvelope(w, 422, accessEnvelope{OK: false, ErrorCode: "INVALID_INPUT", Message: err.Error(), RequestID: requestID})
			return true
		}
		caller := strings.TrimSpace(r.Header.Get("x-customer-id"))
		if caller == "" {
			caller = "anon"
		}
		if !httpConsoleRateLimiter.Allow(instanceID + ":" + caller) {
			writeAccessEnvelope(w, 429, accessEnvelope{OK: false, ErrorCode: "RATE_LIMITED", Message: "too many commands", RequestID: requestID, Data: map[string]any{"retry_after_ms": 3000}})
			return true
		}
		socketPath := systemdConsoleSocketPath(instanceID)
		if strings.TrimSpace(socketPath) == "" {
			writeAccessEnvelope(w, 409, accessEnvelope{OK: false, ErrorCode: "CONSOLE_UNAVAILABLE", Message: "console socket path unavailable", RequestID: requestID})
			return true
		}
		if err := writeConsoleCommand(socketPath, command); err != nil {
			code := "CONSOLE_UNAVAILABLE"
			msg := err.Error()
			lower := strings.ToLower(msg)
			if strings.Contains(lower, "permission") {
				code = "PERMISSION_DENIED"
			} else if strings.Contains(lower, "no such file") || strings.Contains(lower, "unavailable") {
				msg = "Console socket not found. Make sure the game server is running via the agent wrapper (agent --wrapper)."
			}
			writeAccessEnvelope(w, 409, accessEnvelope{OK: false, ErrorCode: code, Message: msg, RequestID: requestID})
			return true
		}
		s := globalConsoleSessions.getOrCreate(instanceID, unit)
		if s == nil {
			writeAccessEnvelope(w, 503, accessEnvelope{OK: false, ErrorCode: "CONSOLE_CAPACITY", Message: "console reader capacity reached", RequestID: requestID})
			return true
		}
		s.appendLine("meta", "> "+redactCommandForMeta(command), "info")
		writeAccessEnvelope(w, 200, accessEnvelope{OK: true, RequestID: requestID, Data: map[string]any{"accepted": true, "sent_at": time.Now().UTC().Format(time.RFC3339), "correlation_id": correlationID}})
		return true
	default:
		writeAccessEnvelope(w, 404, accessEnvelope{OK: false, ErrorCode: "INVALID_INPUT", Message: "unknown console action", RequestID: requestID})
		return true
	}
}

func redactCommandForMeta(cmd string) string {
	lower := strings.ToLower(cmd)
	if strings.Contains(lower, "password") || strings.Contains(lower, "passwd") || strings.Contains(lower, "token") || strings.Contains(lower, "secret") || strings.Contains(lower, "apikey") || strings.Contains(lower, "api_key") {
		return "[redacted-command]"
	}
	return cmd
}
