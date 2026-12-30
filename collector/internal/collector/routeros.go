package collector

import (
	"bufio"
	"context"
	"crypto/md5"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net"
	"strconv"
	"strings"
	"time"
)

type apiSentence struct {
	command string
	attrs   map[string]string
}

type rosClient struct {
	conn net.Conn
	r    *bufio.Reader
	w    *bufio.Writer
}

type QueueObservation struct {
	SourceKey     string
	Identity      string
	Method        string
	SourceID      string
	Target        *string
	TxBytes       int64
	RxBytes       int64
	TxBPS         *int64
	RxBPS         *int64
	UptimeSeconds *int64
	Online        *bool
}

func readRouterQueues(ctx context.Context, addr, username, password string) ([]QueueObservation, error) {
	dialer := net.Dialer{Timeout: 5 * time.Second}
	conn, err := dialer.DialContext(ctx, "tcp", addr)
	if err != nil {
		return nil, err
	}
	defer conn.Close()
	deadline, ok := ctx.Deadline()
	if !ok {
		deadline = time.Now().Add(10 * time.Second)
	}
	_ = conn.SetDeadline(deadline)
	c := &rosClient{conn: conn, r: bufio.NewReader(conn), w: bufio.NewWriter(conn)}
	if err := c.login(username, password); err != nil {
		return nil, err
	}
	sessions, err := c.command("/ppp/active/print", "=.proplist=name,address,uptime,service")
	if err != nil {
		return nil, err
	}
	active := make(map[string]map[string]string, len(sessions))
	for _, row := range sessions {
		if !strings.EqualFold(row["service"], "pppoe") || row["name"] == "" {
			continue
		}
		active[row["name"]] = row
	}
	queues, err := c.command("/queue/simple/print", "=.proplist=.id,name,target,bytes,rate,disabled")
	if err != nil {
		return nil, err
	}
	out := make([]QueueObservation, 0, len(queues))
	for _, q := range queues {
		if q["name"] == "" || q["bytes"] == "" {
			continue
		}
		counts, ok := parsePair(q["bytes"])
		if !ok {
			continue
		}
		identity, method, sourceKey, ppp := identifyQueue(q)
		if identity == "" {
			continue
		}
		item := QueueObservation{SourceKey: sourceKey, Identity: identity, Method: method,
			SourceID: q[".id"], TxBytes: counts[0], RxBytes: counts[1]}
		if q["target"] != "" {
			t := q["target"]
			item.Target = &t
		}
		if rates, ok := parsePair(q["rate"]); ok {
			tx, rx := rates[0], rates[1]
			item.TxBPS, item.RxBPS = &tx, &rx
		}
		if ppp {
			session, online := active[identity]
			b := online
			item.Online = &b
			if online {
				if seconds, ok := parseUptime(session["uptime"]); ok {
					item.UptimeSeconds = &seconds
				}
				if item.Target == nil && session["address"] != "" {
					t := session["address"]
					item.Target = &t
				}
			}
		}
		if strings.EqualFold(q["disabled"], "true") {
			b := false
			item.Online = &b
		}
		out = append(out, item)
	}
	return out, nil
}

func identifyQueue(q map[string]string) (identity, method, key string, ppp bool) {
	name := strings.TrimSpace(q["name"])
	if strings.HasPrefix(name, "<pppoe-") && strings.HasSuffix(name, ">") {
		identity = strings.TrimSuffix(strings.TrimPrefix(name, "<pppoe-"), ">")
		return identity, "PPPoE", "pppoe:" + identity, true
	}
	target := strings.TrimSpace(strings.TrimSuffix(q["target"], "/32"))
	if net.ParseIP(target) != nil {
		return target, "IPoE/Static", "ip:" + target, false
	}
	return name, "Unclassified", "queue:" + name, false
}

func parsePair(raw string) ([2]int64, bool) {
	var out [2]int64
	parts := strings.Split(raw, "/")
	if len(parts) != 2 {
		return out, false
	}
	for i, part := range parts {
		v, err := strconv.ParseInt(strings.TrimSpace(part), 10, 64)
		if err != nil || v < 0 {
			return out, false
		}
		out[i] = v
	}
	return out, true
}

func parseUptime(raw string) (int64, bool) {
	if raw == "" {
		return 0, false
	}
	var total int64
	number := ""
	for _, r := range raw {
		if r >= '0' && r <= '9' {
			number += string(r)
			continue
		}
		if number == "" {
			continue
		}
		value, err := strconv.ParseInt(number, 10, 64)
		if err != nil {
			return 0, false
		}
		switch r {
		case 'w':
			total += value * 7 * 24 * 3600
		case 'd':
			total += value * 24 * 3600
		case 'h':
			total += value * 3600
		case 'm':
			total += value * 60
		case 's':
			total += value
		}
		number = ""
	}
	if number != "" {
		value, err := strconv.ParseInt(number, 10, 64)
		if err != nil {
			return 0, false
		}
		total += value
	}
	return total, total > 0
}

func (c *rosClient) login(username, password string) error {
	result, err := c.command("/login", "=name="+username, "=password="+password)
	if err != nil {
		result, err = c.command("/login")
		if err != nil {
			return err
		}
	}
	var challenge string
	for _, row := range result {
		challenge = row["ret"]
	}
	if challenge == "" {
		return nil
	}
	challengeBytes, decodeErr := hex.DecodeString(challenge)
	if decodeErr != nil {
		return errors.New("RouterOS API returned an invalid login challenge")
	}
	input := append([]byte{0}, []byte(password)...)
	input = append(input, challengeBytes...)
	digest := md5.Sum(input)
	response := "00" + hex.EncodeToString(digest[:])
	_, err = c.command("/login", "=name="+username, "=response="+response)
	return err
}

func (c *rosClient) command(command string, words ...string) ([]map[string]string, error) {
	if err := c.writeSentence(append([]string{command}, words...)); err != nil {
		return nil, err
	}
	rows := make([]map[string]string, 0)
	for {
		sentence, err := c.readSentence()
		if err != nil {
			return nil, err
		}
		if sentence.command == "!re" {
			rows = append(rows, sentence.attrs)
			continue
		}
		if sentence.command == "!trap" || sentence.command == "!fatal" {
			message := sentence.attrs["message"]
			if message == "" {
				message = "RouterOS API command failed"
			}
			return rows, errors.New(message)
		}
		if sentence.command == "!done" {
			if len(sentence.attrs) > 0 {
				rows = append(rows, sentence.attrs)
			}
			return rows, nil
		}
		return nil, fmt.Errorf("unexpected RouterOS API response %q", sentence.command)
	}
}

func (c *rosClient) writeSentence(words []string) error {
	for _, word := range words {
		if err := writeRouterWord(c.w, []byte(word)); err != nil {
			return err
		}
	}
	if err := c.w.WriteByte(0); err != nil {
		return err
	}
	return c.w.Flush()
}

func (c *rosClient) readSentence() (apiSentence, error) {
	s := apiSentence{attrs: map[string]string{}}
	for {
		word, err := readRouterWord(c.r)
		if err != nil {
			return s, err
		}
		if len(word) == 0 {
			return s, nil
		}
		text := string(word)
		if s.command == "" {
			s.command = text
			continue
		}
		if strings.HasPrefix(text, "=") {
			if i := strings.IndexByte(text[1:], '='); i >= 0 {
				s.attrs[text[1:1+i]] = text[2+i:]
			}
		}
	}
}

func writeRouterWord(w io.Writer, data []byte) error {
	n := len(data)
	var header []byte
	switch {
	case n < 0x80:
		header = []byte{byte(n)}
	case n < 0x4000:
		n |= 0x8000
		header = []byte{byte(n >> 8), byte(n)}
	case n < 0x200000:
		n |= 0xC00000
		header = []byte{byte(n >> 16), byte(n >> 8), byte(n)}
	case n < 0x10000000:
		n |= 0xE0000000
		header = []byte{byte(n >> 24), byte(n >> 16), byte(n >> 8), byte(n)}
	default:
		header = []byte{0xF0, byte(n >> 24), byte(n >> 16), byte(n >> 8), byte(n)}
	}
	if _, err := w.Write(header); err != nil {
		return err
	}
	_, err := w.Write(data)
	return err
}

func readRouterWord(r io.Reader) ([]byte, error) {
	first := []byte{0}
	if _, err := io.ReadFull(r, first); err != nil {
		return nil, err
	}
	if first[0] == 0 {
		return nil, nil
	}
	n := int(first[0])
	switch {
	case first[0]&0x80 == 0:
	case first[0]&0xC0 == 0x80:
		rest := []byte{0}
		if _, err := io.ReadFull(r, rest); err != nil {
			return nil, err
		}
		n = (int(first[0]&0x3F) << 8) | int(rest[0])
	case first[0]&0xE0 == 0xC0:
		rest := []byte{0, 0}
		if _, err := io.ReadFull(r, rest); err != nil {
			return nil, err
		}
		n = (int(first[0]&0x1F) << 16) | (int(rest[0]) << 8) | int(rest[1])
	case first[0]&0xF0 == 0xE0:
		rest := []byte{0, 0, 0}
		if _, err := io.ReadFull(r, rest); err != nil {
			return nil, err
		}
		n = (int(first[0]&0x0F) << 24) | (int(rest[0]) << 16) | (int(rest[1]) << 8) | int(rest[2])
	case first[0] == 0xF0:
		rest := []byte{0, 0, 0, 0}
		if _, err := io.ReadFull(r, rest); err != nil {
			return nil, err
		}
		n = (int(rest[0]) << 24) | (int(rest[1]) << 16) | (int(rest[2]) << 8) | int(rest[3])
	default:
		return nil, errors.New("invalid RouterOS API word length")
	}
	if n < 0 || n > 16*1024*1024 {
		return nil, errors.New("RouterOS API word exceeds the 16 MiB limit")
	}
	word := make([]byte, n)
	_, err := io.ReadFull(r, word)
	return word, err
}
