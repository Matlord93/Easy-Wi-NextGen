package main

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/binary"
	"errors"
	"fmt"
	"strconv"
	"time"

	"easywi/agent/internal/jobs"
)

const (
	satisfactoryQueryTimeout     = 3 * time.Second
	satisfactoryQueryMaxResponse = 4096
	satisfactoryQueryProtocol    = "satisfactory"
)

func satisfactoryQueryResult(jobID, host, port string) jobs.Result {
	startedAt := time.Now()
	status, data, err := querySatisfactory(context.Background(), host, port)
	message := ""
	if err != nil {
		status = "offline"
		message = err.Error()
	}

	return jobs.Result{
		JobID:     jobID,
		Status:    "success",
		Output:    buildQueryOutput(status, satisfactoryQueryProtocol, message, startedAt, data),
		Completed: time.Now().UTC(),
	}
}

func querySatisfactory(ctx context.Context, host, port string) (string, map[string]string, error) {
	portNum, err := strconv.Atoi(port)
	if err != nil || portNum <= 0 || portNum > 65535 {
		return "", nil, fmt.Errorf("invalid port %q", port)
	}

	ctx, cancel := context.WithTimeout(ctx, satisfactoryQueryTimeout)
	defer cancel()
	conn, err := dialQueryContext(ctx, "udp", host, strconv.Itoa(portNum), satisfactoryQueryTimeout)
	if err != nil {
		return "", nil, fmt.Errorf("dial satisfactory query: %w", err)
	}
	defer func() { _ = conn.Close() }()

	deadline, _ := ctx.Deadline()
	if err := conn.SetDeadline(deadline); err != nil {
		return "", nil, fmt.Errorf("set satisfactory query deadline: %w", err)
	}
	stop := context.AfterFunc(ctx, func() { _ = conn.Close() })
	defer stop()

	// Lightweight Query API, version 1: poll header, an echoed 64-bit cookie, then the end marker.
	request := [13]byte{0xd5, 0xf6, 0x00, 0x01, 12: 0x01}
	if _, err := rand.Read(request[4:12]); err != nil {
		return "", nil, fmt.Errorf("generate satisfactory query cookie: %w", err)
	}
	if _, err := conn.Write(request[:]); err != nil {
		if ctx.Err() != nil {
			return "", nil, ctx.Err()
		}
		return "", nil, fmt.Errorf("write satisfactory query: %w", err)
	}

	var response [satisfactoryQueryMaxResponse + 1]byte
	size, err := conn.Read(response[:])
	if err != nil {
		if ctx.Err() != nil {
			return "", nil, ctx.Err()
		}
		return "", nil, fmt.Errorf("read satisfactory query: %w", err)
	}
	return parseSatisfactoryQueryResponse(response[:size], request[4:12])
}

func parseSatisfactoryQueryResponse(response, cookie []byte) (string, map[string]string, error) {
	if len(response) < 29 || len(response) > satisfactoryQueryMaxResponse ||
		!bytes.Equal(response[:4], []byte{0xd5, 0xf6, 0x01, 0x01}) {
		return "", nil, errors.New("invalid satisfactory query response header or length")
	}
	if !bytes.Equal(response[4:12], cookie) {
		return "", nil, errors.New("satisfactory query response cookie mismatch")
	}
	// The changelist and flags precede three-byte substates and a length-prefixed server name.
	// Neither the substates nor the name is required for our status and version display.
	nameOffset := 26 + 3*int(response[25])
	if len(response) < nameOffset+3 {
		return "", nil, errors.New("truncated satisfactory query substates")
	}
	nameLength := int(binary.LittleEndian.Uint16(response[nameOffset : nameOffset+2]))
	if len(response) != nameOffset+2+nameLength+1 || response[len(response)-1] != 0x01 {
		return "", nil, errors.New("invalid satisfactory query response name length or end marker")
	}

	var status string
	switch response[12] {
	case 1, 3: // Idle and Playing
		status = "online"
	case 2: // Loading
		status = "starting"
	default:
		return "", nil, fmt.Errorf("unsupported satisfactory query server state %d", response[12])
	}

	data := make(map[string]string)
	if changelist := binary.LittleEndian.Uint32(response[13:17]); changelist != 0 {
		data["version"] = strconv.FormatUint(uint64(changelist), 10)
	}
	return status, data, nil
}
