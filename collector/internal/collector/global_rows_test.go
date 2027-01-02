package collector

import (
	"strings"
	"testing"
	"time"
)

func TestGlobalMissingRowEnd(t *testing.T) {
	rows := parseGlobalRows([]byte("<tr><td>GPON0/1:17</td><td>N/A</td><td>NULL</td><td>NULL</td><td>NULL</td><TR class='onu'><td>GPON0/1:18</td><td>N/A</td><td>-7.04</td><td>2.55</td><td>0.00</td></tr>"))
	if len(rows) != 2 || len(rows[0]) != 5 || len(rows[1]) != 5 || rows[0][2] != "NULL" || rows[1][0] != "GPON0/1:18" || rows[1][2] != "-7.04" {
		t.Fatalf("ONU row boundaries lost: %v", rows)
	}
}

func row(cells ...string) string {
	return "<tr><td>" + strings.Join(cells, "</td><td>") + "</td></tr>"
}

func TestGlobalMetadataAndDyingGasp(t *testing.T) {
	auth := row("GPON0/1:7", "Offline", "Test ONU", "Model A", "default", "Sn", "DEMO12345678") +
		row("GPON0/1:8", "Online", "Demo", "Model B", "default", "Password", "secret-fixture") +
		row("GPON0/1:9", "Online", "Demo", "Model C", "base", "SN", "DEMO12345679")
	status := row("GPON0/1:7", "enable", "disable", "dyinggasp", "-", "1970:01:02 01:00:00", "1970:01:02 01:01:00", "Power Off", "00:01:00") +
		row("GPON0/1:8", "enable", "enable", "working", "-", "N/A", "NULL", "N/A", "2 01:02:03") +
		row("GPON0/1:9", "enable", "enable", "working", "-", "1970:01:02 01:00:00", "NULL", "N/A", "00:04:01") +
		row("GPON0/1:10", "enable", "enable", "logging", "-", "NULL", "NULL", "NULL", "NULL")
	optics := row("GPON0/1:7", "N/A", "-19", "2", "0") + row("GPON0/1:9", "Demo", "-20.0", "2.3", "0")
	all := map[string]*globalONU{}
	if err := mergeGlobalRows(all, 1, []byte(auth), []byte(status), []byte(optics), true); err != nil {
		t.Fatal(err)
	}
	if len(all) != 4 {
		t.Fatal(len(all))
	}
	d := all["GPON0/1:7"]
	if d.status != "offline" || d.reason == nil || *d.reason != "Power Off" || d.serial == nil || *d.serial != "DEMO12345678" || d.rxONU != nil || d.uptime != nil ||
		d.details["model"] != "Model A" || d.details["last_deregister_raw"] != "1970:01:02 01:01:00" || d.details["clock_quality"] != "unverified" {
		t.Fatalf("bad dying gasp record: %#v", d)
	}
	online := all["GPON0/1:9"]
	if online.status != "online" || online.rxONU == nil || *online.rxONU != -20 || online.rxOLT != nil || online.uptime == nil || *online.uptime != 241 || online.reason != nil {
		t.Fatalf("bad online record: %#v", online)
	}
	if all["GPON0/1:8"].serial != nil || all["GPON0/1:8"].uptime == nil || *all["GPON0/1:8"].uptime != 176523 {
		t.Fatal("auth secret leaked or bad day uptime")
	}
	if all["GPON0/1:10"].status != "unknown" || all["GPON0/1:10"].serial != nil {
		t.Fatal("unregistered row invented identity or offline")
	}
	if mergeGlobalRows(map[string]*globalONU{}, 1, []byte(auth), []byte("<html>unexpected</html>"), nil, false) == nil {
		t.Fatal("malformed status silently succeeded")
	}
	if mergeGlobalRows(map[string]*globalONU{}, 1, []byte(auth), []byte("<html>loginmanagement</html>"), nil, false) == nil {
		t.Fatal("login page silently succeeded")
	}
	if parseOptical("NaN", -45, 10) != nil || parseGlobalDuration("00:99:00") != nil {
		t.Fatal("invalid value accepted")
	}
}

func TestGlobalOpticsCadenceAndIdentity(t *testing.T) {
	at := time.Now()
	rx := -21.0
	serial := "DEMO12345678"
	old := OLTSample{At: at, OpticalAt: &at, Serial: &serial, PON: 1, ONU: 7, Status: "online", RXONU: &rx}
	cache := map[[2]int]OLTSample{{1, 7}: old}
	rows := []OLTSample{{At: at.Add(time.Minute), Serial: &serial, PON: 1, ONU: 7, Status: "online"}}
	cache = reuseGlobalOptics(rows, cache, false)
	if rows[0].RXONU == nil || !rows[0].OpticalAt.Equal(at) {
		t.Fatal("cache failed or timestamp inflated")
	}
	rows[0] = OLTSample{At: at.Add(2 * time.Minute), Serial: &serial, PON: 1, ONU: 7, Status: "offline"}
	cache = reuseGlobalOptics(rows, cache, false)
	if len(cache) != 0 || rows[0].RXONU != nil {
		t.Fatal("offline must invalidate optical cache")
	}
	rows[0] = OLTSample{At: at.Add(3 * time.Minute), Serial: &serial, PON: 1, ONU: 7, Status: "online"}
	reuseGlobalOptics(rows, cache, false)
	if rows[0].RXONU != nil {
		t.Fatal("reconnect cannot reuse old optical value")
	}
	other := "OTHER1234567"
	rows[0] = OLTSample{At: at.Add(time.Minute), Serial: &other, PON: 1, ONU: 7, Status: "online"}
	reuseGlobalOptics(rows, map[[2]int]OLTSample{{1, 7}: old}, false)
	if rows[0].RXONU != nil {
		t.Fatal("replacement serial reused previous optical value")
	}
}

func TestACSCandidateProjection(t *testing.T) {
	for _, path := range pppoePaths() {
		if strings.Contains(strings.ToLower(path), "password") || !strings.HasSuffix(path, ".Username") {
			t.Fatal("projection must contain username only")
		}
	}
	device := map[string]any{"Device": map[string]any{"PPP": map[string]any{"Interface": map[string]any{
		"1": map[string]any{"Username": map[string]any{"_value": "sample-a", "_timestamp": "2026-01-01T00:00:00Z"}, "Password": map[string]any{"_value": "dummy"}},
		"2": map[string]any{"Username": map[string]any{"_value": "sample-b"}},
	}}}}
	got := projectedPPPoE(device)
	if len(got) != 2 || got[0].Username != "sample-a" || got[0].ObservedAt == nil || got[1].Username != "sample-b" || got[1].ObservedAt != nil {
		t.Fatalf("bad candidates: %+v", got)
	}
}
