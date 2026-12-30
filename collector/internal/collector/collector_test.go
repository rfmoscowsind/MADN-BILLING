package collector

import (
	"bytes"
	"io"
	"strings"
	"testing"
)

func TestParsePair(t *testing.T) {
	got, ok := parsePair("105/204")
	if !ok || got != [2]int64{105, 204} {
		t.Fatalf("parsePair returned %v, %t", got, ok)
	}
	if _, ok := parsePair("105/-1"); ok {
		t.Fatal("negative queue counter was accepted")
	}
}

func TestParseUptime(t *testing.T) {
	got, ok := parseUptime("2w3d4h5m6s")
	if !ok || got != 1_483_506 {
		t.Fatalf("parseUptime returned %d, %t", got, ok)
	}
}

func TestIdentifyQueue(t *testing.T) {
	identity, method, key, ppp := identifyQueue(map[string]string{"name": "<pppoe-customer-01>", "target": "10.0.0.2/32"})
	if identity != "customer-01" || method != "PPPoE" || key != "pppoe:customer-01" || !ppp {
		t.Fatalf("unexpected PPPoE identity: %q %q %q %t", identity, method, key, ppp)
	}
	identity, method, key, ppp = identifyQueue(map[string]string{"name": "static-cpe", "target": "10.0.0.3/32"})
	if identity != "10.0.0.3" || method != "IPoE/Static" || key != "ip:10.0.0.3" || ppp {
		t.Fatalf("unexpected static identity: %q %q %q %t", identity, method, key, ppp)
	}
}

func TestRouterWordLengthRoundTrip(t *testing.T) {
	for _, size := range []int{0, 1, 127, 128, 16383, 16384, 1 << 20} {
		input := bytes.Repeat([]byte("a"), size)
		var wire bytes.Buffer
		if err := writeRouterWord(&wire, input); err != nil {
			t.Fatalf("write size %d: %v", size, err)
		}
		got, err := readRouterWord(&wire)
		if err != nil {
			t.Fatalf("read size %d: %v", size, err)
		}
		if !bytes.Equal(got, input) {
			t.Fatalf("round trip mismatch for %d bytes", size)
		}
	}
}

func TestHSGQONUIndex(t *testing.T) {
	for raw, want := range map[int]int{16777473: 1, 16777728: 256, 17: 17} {
		if got := hsgqONUIndex(raw); got != want {
			t.Fatalf("hsgqONUIndex(%d) = %d, want %d", raw, got, want)
		}
	}
}

func TestGlobalRowsAndOptics(t *testing.T) {
	body := []byte("<table><tr><td>GPON0/1:2</td><td>ready</td><td>-23.5</td></tr></table>")
	rows := parseGlobalRows(body)
	if len(rows) != 1 || rows[0][0] != "GPON0/1:2" {
		t.Fatalf("unexpected Global row parse: %#v", rows)
	}
	value := parseOptical("-23.5 dBm", -45, -1)
	if value == nil || *value != -23.5 {
		t.Fatalf("unexpected optical parse: %v", value)
	}
	if parseOptical("65535", -45, 10) != nil {
		t.Fatal("sentinel optical value should be unknown")
	}
}

func TestRouterWordRejectsOversize(t *testing.T) {
	wire := []byte{0xF0, 0x01, 0x00, 0x00, 0x01}
	if _, err := readRouterWord(bytes.NewReader(wire)); err == nil {
		t.Fatal("oversized RouterOS word was accepted")
	}
}

func TestRouterWordNeedsCompletePayload(t *testing.T) {
	wire := []byte{3, 'a', 'b'}
	if _, err := readRouterWord(bytes.NewReader(wire)); err == nil || err == io.EOF {
		t.Fatalf("incomplete payload error = %v", err)
	}
}

func TestParsePONList(t *testing.T) {
	got, err := parsePONList("0, 1,0")
	if err != nil || len(got) != 2 || got[0] != 0 || got[1] != 1 {
		t.Fatalf("parsePONList returned %v, %v", got, err)
	}
	if _, err := parsePONList("1;2"); err == nil || !strings.Contains(err.Error(), "comma-separated") {
		t.Fatalf("invalid PON list error = %v", err)
	}
}
