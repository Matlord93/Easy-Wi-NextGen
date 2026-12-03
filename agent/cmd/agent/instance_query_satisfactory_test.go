package main

import (
	"bytes"
	"context"
	"encoding/binary"
	"errors"
	"net"
	"strconv"
	"strings"
	"testing"
	"time"

	"easywi/agent/internal/jobs"
)

func TestSatisfactoryQueryJobsUseLightweightProtocol(t *testing.T) {
	tests := []struct {
		name        string
		serverState byte
		wantStatus  string
		query       func(jobs.Job) (jobs.Result, func() error)
	}{
		{"instance query idle", 1, "online", queryInstanceNetwork},
		{"server status loading", 2, "starting", handleServerStatusCheck},
		{"instance query playing", 3, "online", queryInstanceNetwork},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			port := serveSatisfactoryQuery(t, func(request []byte) []byte {
				return satisfactoryQueryFixture(request[4:12], tt.serverState, 523335)
			})
			result, _ := tt.query(jobs.Job{
				ID: "job-satisfactory",
				Payload: map[string]any{
					"host":         "127.0.0.1",
					"network_mode": "host",
					"query_port":   strconv.Itoa(port),
					"game_port":    "1",
					"query_type":   "satisfactory",
				},
			})
			if result.Status != "success" || result.Output["engine"] != "satisfactory" ||
				result.Output["status"] != tt.wantStatus || result.Output["version"] != "523335" {
				t.Fatalf("unexpected result: %+v", result)
			}
			for _, field := range []string{"players", "max_players", "map"} {
				if _, exists := result.Output[field]; exists {
					t.Errorf("query reported unsupported field %q: %+v", field, result.Output)
				}
			}
		})
	}
}

func TestSatisfactoryQueryHTTPReportsUnknownCountsAndVersion(t *testing.T) {
	port := serveSatisfactoryQuery(t, func(request []byte) []byte {
		return satisfactoryQueryFixture(request[4:12], 1, 0)
	})
	result := performProtocolQuery(context.Background(), "satisfactory", "127.0.0.1", port, "request-id", &queryHTTPDebug{})
	if !result.OK || result.Data == nil {
		t.Fatalf("unexpected response: %+v", result)
	}
	if data := result.Data; data.Status != "online" || data.Version != "" || data.PlayersOnline != nil || data.PlayersMax != nil {
		t.Fatalf("unexpected response data: %+v", data)
	}
}

func TestSatisfactoryQueryRejectsUnrelatedDatagram(t *testing.T) {
	port := serveSatisfactoryQuery(t, func(request []byte) []byte {
		reply := satisfactoryQueryFixture(request[4:12], 3, 523335)
		reply[4] ^= 0xff
		return reply
	})
	_, data, err := querySatisfactory(context.Background(), "127.0.0.1", strconv.Itoa(port))
	if err == nil || !strings.Contains(err.Error(), "cookie mismatch") || data != nil {
		t.Fatalf("got data=%v, err=%v, want cookie mismatch", data, err)
	}
}

func TestSatisfactoryQueryRespectsContextCancellation(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	port := serveSatisfactoryQuery(t, func([]byte) []byte {
		cancel()
		return nil
	})
	_, _, err := querySatisfactory(ctx, "127.0.0.1", strconv.Itoa(port))
	if !errors.Is(err, context.Canceled) {
		t.Fatalf("got err=%v, want context cancellation", err)
	}
}

func TestSatisfactoryQueryRejectsMalformedResponses(t *testing.T) {
	cookie := []byte{1, 2, 3, 4, 5, 6, 7, 8}
	tests := []struct {
		name   string
		mutate func([]byte) []byte
	}{
		{"truncated header", func(reply []byte) []byte { return reply[:20] }},
		{"unsupported protocol version", func(reply []byte) []byte { reply[3] = 2; return reply }},
		{"unsupported server state", func(reply []byte) []byte { reply[12] = 4; return reply }},
		{"truncated substates", func(reply []byte) []byte { reply[25] = 255; return reply }},
		{"truncated name", func(reply []byte) []byte { return reply[:len(reply)-1] }},
		{"missing marker", func(reply []byte) []byte { reply[len(reply)-1] = 0; return reply }},
		{"oversize datagram", func(reply []byte) []byte { return append(reply, make([]byte, satisfactoryQueryMaxResponse)...) }},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			reply := tt.mutate(satisfactoryQueryFixture(cookie, 3, 523335))
			if status, data, err := parseSatisfactoryQueryResponse(reply, cookie); err == nil {
				t.Errorf("accepted malformed reply: status=%q, data=%v", status, data)
			}
		})
	}
}

func serveSatisfactoryQuery(t *testing.T, response func([]byte) []byte) int {
	t.Helper()
	conn, err := net.ListenUDP("udp4", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1)})
	if err != nil {
		t.Fatalf("listen UDP: %v", err)
	}
	if err := conn.SetDeadline(time.Now().Add(5 * time.Second)); err != nil {
		_ = conn.Close()
		t.Fatalf("set UDP deadline: %v", err)
	}
	done := make(chan struct{})
	t.Cleanup(func() {
		_ = conn.Close()
		<-done
	})

	go func() {
		defer close(done)
		var request [14]byte
		size, from, err := conn.ReadFromUDP(request[:])
		if err != nil {
			if !errors.Is(err, net.ErrClosed) {
				t.Errorf("read poll: %v", err)
			}
			return
		}
		if size != 13 || !bytes.Equal(request[:4], []byte{0xd5, 0xf6, 0x00, 0x01}) || request[12] != 0x01 {
			t.Errorf("unexpected poll: %x", request[:size])
			return
		}
		if reply := response(request[:size]); reply != nil {
			if _, err := conn.WriteToUDP(reply, from); err != nil {
				t.Errorf("write reply: %v", err)
			}
		}
	}()
	return conn.LocalAddr().(*net.UDPAddr).Port
}

func satisfactoryQueryFixture(cookie []byte, state byte, changelist uint32) []byte {
	const name = "Testfabrik"
	reply := []byte{0xd5, 0xf6, 0x01, 0x01}
	reply = append(reply, cookie...)
	reply = append(reply, state)
	reply = binary.LittleEndian.AppendUint32(reply, changelist)
	reply = binary.LittleEndian.AppendUint64(reply, 0) // Flags
	reply = append(reply, 1, 0xfe, 0x0a, 0x00)         // One unknown substate
	reply = binary.LittleEndian.AppendUint16(reply, uint16(len(name)))
	reply = append(reply, name...)
	return append(reply, 0x01)
}
