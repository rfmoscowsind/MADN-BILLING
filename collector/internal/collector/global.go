package collector

import (
	"bytes"
	"context"
	"crypto/sha256"
	"crypto/tls"
	"encoding/hex"
	"errors"
	"fmt"
	"html"
	"io"
	"math"
	"net/http"
	"net/http/cookiejar"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"time"
)

var (
	globalRowRE    = regexp.MustCompile("(?is)<tr\\b[^>]*>")
	globalRowEndRE = regexp.MustCompile("(?i)</tr\\s*>")
	globalCellRE   = regexp.MustCompile("(?is)<t[dh]\\b[^>]*>(.*?)</t[dh]>")
	globalTagRE    = regexp.MustCompile("(?is)<[^>]+>")
	globalKeyRE    = regexp.MustCompile("(?i)^GPON[0-9]+/[0-9]+:[0-9]+$")
	globalNumRE    = regexp.MustCompile("(?i)GPON[0-9]+/([0-9]+):([0-9]+)")
)

type globalONU struct {
	pon, onu int
	serial   *string
	status   string
	raw      *string
	rxONU    *float64
	txONU    *float64
	rxOLT    *float64
	reason   *string
	details  map[string]string
	uptime   *int64
}

func readGlobal(ctx context.Context, cfg Config, withOptical bool) ([]OLTSample, error) {
	base, err := url.Parse(cfg.GlobalURL)
	if err != nil || (base.Scheme != "http" && base.Scheme != "https") || base.Host == "" {
		return nil, errors.New("GLOBAL_OLT_URL must be an absolute HTTP(S) URL")
	}
	jar, _ := cookiejar.New(nil)
	transport, err := globalTransport(cfg, base)
	if err != nil {
		return nil, err
	}
	defer transport.CloseIdleConnections()
	client := &http.Client{Jar: jar, Transport: transport, Timeout: cfg.HTTPTimeout, CheckRedirect: func(req *http.Request, via []*http.Request) error {
		if req.URL.Host != base.Host || req.URL.Scheme != base.Scheme || len(via) >= 8 {
			return errors.New("Global OLT redirect outside configured origin or limit reached")
		}
		return nil
	}}
	get := func(path string, values url.Values) ([]byte, error) {
		u := *base
		u.Path = strings.TrimRight(base.Path, "/") + path
		u.RawQuery = values.Encode()
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, u.String(), nil)
		if err != nil {
			return nil, err
		}
		req.Header.Set("User-Agent", "MADN-BILLING-Collector/1.0")
		return doOLTRequest(client, req)
	}
	post := func(path string, values url.Values) ([]byte, error) {
		u := *base
		u.Path = strings.TrimRight(base.Path, "/") + path
		req, err := http.NewRequestWithContext(ctx, http.MethodPost, u.String(), strings.NewReader(values.Encode()))
		if err != nil {
			return nil, err
		}
		req.Header.Set("Content-Type", "application/x-www-form-urlencoded")
		req.Header.Set("User-Agent", "MADN-BILLING-Collector/1.0")
		return doOLTRequest(client, req)
	}
	if _, err := get("/", nil); err != nil {
		return nil, err
	}
	if _, err := get("/action/login_first.html", nil); err != nil {
		return nil, err
	}
	loginValues := url.Values{"user": {cfg.GlobalUser}, "pass": {cfg.GlobalPass}, "who": {"100"}}
	body, err := post("/action/main.html", loginValues)
	if err != nil {
		return nil, err
	}
	lower := strings.ToLower(string(body))
	if strings.Contains(lower, "loginmanagement") || strings.Contains(lower, "verification_code") {
		body, err = post("/action/login.html", loginValues)
		if err != nil {
			return nil, err
		}
	}
	body, err = get("/action/main.html", nil)
	if err != nil {
		return nil, err
	}
	if loginPage(string(body)) {
		return nil, errors.New("Global OLT login was rejected")
	}

	pons, err := parsePONList(cfg.GlobalPONs)
	if err != nil {
		return nil, err
	}
	all := map[string]*globalONU{}
	for _, pon := range pons {
		common := url.Values{"who": {"0"}, "ponid": {strconv.Itoa(pon)}, "onuid": {"1"}, "select": {"1"}}
		auth, err := get("/action/onuauthinfo.html", common)
		if err != nil {
			return nil, err
		}
		status, err := get("/action/onustatusinfo.html", common)
		if err != nil {
			return nil, err
		}
		var optical []byte
		if withOptical {
			optical, err = get("/action/pononuopticalinfo.html", common)
			if err != nil {
				return nil, err
			}
		}
		if err := mergeGlobalRows(all, pon, auth, status, optical, withOptical); err != nil {
			return nil, err
		}
	}
	now := time.Now().UTC()
	out := make([]OLTSample, 0, len(all))
	for _, item := range all {
		out = append(out, OLTSample{At: now, OLTID: "global", Vendor: "Global/VSOL", PON: item.pon, ONU: item.onu,
			Serial: item.serial, Status: item.status, RawStatus: item.raw, RXONU: item.rxONU, TXONU: item.txONU,
			RXOLT: item.rxOLT, Reason: item.reason, Details: item.details, UptimeSeconds: item.uptime, Quality: "ok"})
		if withOptical && item.status == "online" && (item.rxONU != nil || item.txONU != nil || item.rxOLT != nil) {
			out[len(out)-1].OpticalAt = &now
		}
	}
	return out, nil
}

// mergeGlobalRows uses the documented columns from the three read-only vendor pages.
// Auth info may be a password or LOID; only SN authentication yields a serial.
func mergeGlobalRows(all map[string]*globalONU, pon int, auth, status, optical []byte, withOptical bool) error {
	for _, page := range [][]byte{auth, status, optical} {
		if len(page) > 0 && loginPage(string(page)) {
			return errors.New("Global OLT session expired")
		}
	}
	seenStatus := 0
	for _, row := range parseGlobalRows(auth) {
		if len(row) < 7 {
			continue
		}
		key, item := globalItem(row[0], pon, all)
		for i, field := range map[int]string{1: "auth_status", 2: "description", 3: "model", 4: "profile", 5: "auth_mode"} {
			putGlobalDetail(item, field, row[i])
		}
		if strings.EqualFold(strings.TrimSpace(row[5]), "sn") {
			item.serial = stringPointer(strings.ToUpper(globalValue(row[6])))
		}
		all[key] = item
	}
	for _, row := range parseGlobalRows(status) {
		if len(row) < 9 {
			continue
		}
		key, item := globalItem(row[0], pon, all)
		raw := globalValue(row[3])
		item.raw = stringPointer(raw)
		switch strings.ToLower(raw) {
		case "working", "online", "up":
			item.status = "online"
		case "offline", "down", "los", "dying-gasp", "dyinggasp", "dying gasp":
			item.status = "offline"
		default:
			item.status = "unknown"
		}
		item.reason = stringPointer(globalValue(row[7]))
		for i, field := range map[int]string{1: "admin_state", 2: "omcc_state", 5: "last_register_raw", 6: "last_deregister_raw", 8: "alive_raw"} {
			putGlobalDetail(item, field, row[i])
		}
		if item.details["last_register_raw"] != "" || item.details["last_deregister_raw"] != "" {
			// Device clock may be epoch/reset. Retain raw evidence, never fabricate an absolute event time.
			item.details["clock_quality"] = "unverified"
		}
		if item.status == "online" {
			item.uptime = parseGlobalDuration(row[8])
		}
		seenStatus++
		all[key] = item
	}
	if seenStatus == 0 {
		return errors.New("Global OLT status page has no recognized ONU rows")
	}
	if withOptical {
		for _, row := range parseGlobalRows(optical) {
			if len(row) < 5 {
				continue
			}
			key, item := globalItem(row[0], pon, all)
			if item.status == "online" {
				item.rxONU = parseOptical(row[2], -45, -1)
				item.txONU = parseOptical(row[3], -10, 10)
				item.rxOLT = parseOptical(row[4], -45, 10)
			}
			all[key] = item
		}
	}
	return nil
}

func globalValue(s string) string {
	s = strings.TrimSpace(s)
	switch strings.ToUpper(s) {
	case "", "N/A", "NULL", "-", "UNKNOWN":
		return ""
	}
	return s
}

func putGlobalDetail(item *globalONU, key, raw string) {
	if v := globalValue(raw); v != "" {
		item.details[key] = v
	}
}

// The vendor returns either HH:MM:SS or D HH:MM:SS. Offline alive time is
// the duration of the last session, not current uptime; it remains raw only.
func parseGlobalDuration(raw string) *int64 {
	parts := strings.Fields(raw)
	if len(parts) < 1 || len(parts) > 2 {
		return nil
	}
	var days int64
	if len(parts) == 2 {
		var err error
		days, err = strconv.ParseInt(parts[0], 10, 64)
		if err != nil || days < 0 || days > 36500 {
			return nil
		}
	}
	hms := strings.Split(parts[len(parts)-1], ":")
	if len(hms) != 3 {
		return nil
	}
	var n [3]int64
	for i, s := range hms {
		v, err := strconv.ParseInt(s, 10, 64)
		if err != nil || v < 0 || (i > 0 && v > 59) || (i == 0 && v > 23) {
			return nil
		}
		n[i] = v
	}
	total := days*86400 + n[0]*3600 + n[1]*60 + n[2]
	return &total
}

func globalTransport(cfg Config, base *url.URL) (*http.Transport, error) {
	tlsConfig := &tls.Config{MinVersion: tls.VersionTLS12}
	if cfg.GlobalCertSHA256 != "" {
		pin, err := hex.DecodeString(cfg.GlobalCertSHA256)
		if err != nil || len(pin) != sha256.Size || base.Scheme != "https" {
			return nil, errors.New("invalid Global HTTPS certificate SHA256 pin")
		}
		// Existing appliances may lack a valid SAN. The configured exact leaf
		// fingerprint replaces CA/hostname validation; never silently disable it.
		tlsConfig.InsecureSkipVerify = true
		tlsConfig.VerifyConnection = func(cs tls.ConnectionState) error {
			if len(cs.PeerCertificates) == 0 {
				return errors.New("Global certificate missing")
			}
			actual := sha256.Sum256(cs.PeerCertificates[0].Raw)
			if !bytes.Equal(actual[:], pin) {
				return errors.New("Global certificate mismatch")
			}
			return nil
		}
	} else if !cfg.GlobalTLSVerify {
		tlsConfig.InsecureSkipVerify = true
	}
	return &http.Transport{TLSClientConfig: tlsConfig}, nil
}

func doOLTRequest(client *http.Client, req *http.Request) ([]byte, error) {
	resp, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	body, err := io.ReadAll(io.LimitReader(resp.Body, 12<<20))
	if err != nil {
		return nil, err
	}
	if resp.StatusCode < 200 || resp.StatusCode >= 400 {
		return nil, fmt.Errorf("Global OLT returned HTTP %d", resp.StatusCode)
	}
	return body, nil
}

func loginPage(body string) bool {
	lower := strings.ToLower(body)
	return strings.Contains(lower, "login_first.html") || strings.Contains(lower, "name=\"pass\"") || strings.Contains(lower, "loginmanagement")
}

func parsePONList(raw string) ([]int, error) {
	out := make([]int, 0)
	seen := map[int]bool{}
	for _, part := range strings.Split(raw, ",") {
		n, err := strconv.Atoi(strings.TrimSpace(part))
		if err != nil || n < 0 || n > 1024 {
			return nil, errors.New("GLOBAL_OLT_PONS must be a comma-separated list of PON indices")
		}
		if !seen[n] {
			out = append(out, n)
			seen[n] = true
		}
	}
	if len(out) == 0 {
		return nil, errors.New("GLOBAL_OLT_PONS is empty")
	}
	return out, nil
}

func parseGlobalRows(body []byte) [][]string {
	// Split at row starts: some firmware omits </tr>, so a missing close
	// must not absorb cells from the next ONU.
	rows := globalRowRE.Split(string(body), -1)
	out := make([][]string, 0, len(rows))
	for _, row := range rows[1:] {
		row = globalRowEndRE.Split(row, 2)[0]
		cells := globalCellRE.FindAllStringSubmatch(row, -1)
		values := make([]string, 0, len(cells))
		for _, cell := range cells {
			text := html.UnescapeString(globalTagRE.ReplaceAllString(cell[1], " "))
			values = append(values, strings.TrimSpace(strings.Join(strings.Fields(text), " ")))
		}
		if len(values) > 0 && globalKeyRE.MatchString(values[0]) {
			out = append(out, values)
		}
	}
	return out
}

func globalItem(label string, fallback int, all map[string]*globalONU) (string, *globalONU) {
	key := strings.ToUpper(globalKeyRE.FindString(label))
	match := globalNumRE.FindStringSubmatch(key)
	pon, onu := fallback, 0
	if len(match) == 3 {
		pon, _ = strconv.Atoi(match[1])
		onu, _ = strconv.Atoi(match[2])
	}
	item := all[key]
	if item == nil {
		item = &globalONU{pon: pon, onu: onu, status: "unknown", details: map[string]string{}}
	}
	return key, item
}

func parseOptical(raw string, min, max float64) *float64 {
	raw = strings.TrimSpace(strings.TrimSuffix(raw, "dBm"))
	value, err := strconv.ParseFloat(raw, 64)
	if err != nil || math.IsNaN(value) || math.IsInf(value, 0) || value < min || value > max || value == 0 {
		return nil
	}
	return &value
}
