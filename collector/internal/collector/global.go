package collector

import (
	"context"
	"crypto/sha256"
	"crypto/tls"
	"errors"
	"fmt"
	"html"
	"io"
	"net/http"
	"net/http/cookiejar"
	"net/url"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"
)

var (
	globalRowRE  = regexp.MustCompile("(?is)<tr\\b[^>]*>")
	globalEndRE  = regexp.MustCompile("(?is)</(?:tr|table)\\s*>")
	globalCellRE = regexp.MustCompile("(?is)<t[dh]\\b[^>]*>(.*?)</t[dh]>")
	globalTagRE  = regexp.MustCompile("(?is)<[^>]+>")
	globalKeyRE  = regexp.MustCompile("(?i)GPON[0-9]+/[0-9]+:[0-9]+")
	globalNumRE  = regexp.MustCompile("(?i)GPON[0-9]+/([0-9]+):([0-9]+)")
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
}

func readGlobal(ctx context.Context, cfg Config) ([]OLTSample, error) {
	base, err := url.Parse(cfg.GlobalURL)
	if err != nil || (base.Scheme != "http" && base.Scheme != "https") || base.Host == "" {
		return nil, errors.New("GLOBAL_OLT_URL must be an absolute HTTP(S) URL")
	}
	jar, _ := cookiejar.New(nil)
	transport := &http.Transport{TLSClientConfig: &tls.Config{MinVersion: tls.VersionTLS12}}
	if pin := os.Getenv("GLOBAL_CERT_SHA256"); pin != "" {
		if base.Scheme != "https" || len(pin) != 64 {
			return nil, errors.New("invalid HTTPS certificate pin")
		}
		// Device certificates may lack SANs. Require an exact operator-supplied leaf fingerprint instead.
		transport.TLSClientConfig.VerifyConnection = func(cs tls.ConnectionState) error {
			if len(cs.PeerCertificates) == 0 || fmt.Sprintf("%x", sha256.Sum256(cs.PeerCertificates[0].Raw)) != pin {
				return errors.New("Global certificate mismatch")
			}
			return nil
		}
		transport.TLSClientConfig.InsecureSkipVerify = true
	}
	defer transport.CloseIdleConnections()
	client := &http.Client{Jar: jar, Transport: transport, Timeout: cfg.HTTPTimeout, CheckRedirect: func(req *http.Request, via []*http.Request) error {
		if req.URL.Host != base.Host || req.URL.Scheme != base.Scheme || len(via) >= 8 {
			return errors.New("Global OLT redirect limit reached")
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
	if _, err := get("/action/login.html", nil); err != nil {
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
		optical, err := get("/action/pononuopticalinfo.html", common)
		if err != nil {
			return nil, err
		}
		for _, row := range parseGlobalRows(auth) {
			if len(row) < 7 {
				continue
			}
			key, item := globalItem(row[0], pon, all)
			serial := strings.TrimSpace(row[6])
			if serial != "" && serial != "-" {
				item.serial = stringPointer(strings.ToUpper(serial))
			}
			all[key] = item
		}
		for _, row := range parseGlobalRows(status) {
			if len(row) < 9 {
				continue
			}
			key, item := globalItem(row[0], pon, all)
			raw := strings.TrimSpace(row[3])
			item.raw = stringPointer(raw)
			switch strings.ToLower(raw) {
			case "working", "online", "up":
				item.status = "online"
			case "offline", "down", "los", "dying-gasp", "dyinggasp":
				item.status = "offline"
			default:
				item.status = "unknown"
			}
			reason := strings.TrimSpace(row[7])
			item.reason = stringPointer(reason)
			all[key] = item
		}
		for _, row := range parseGlobalRows(optical) {
			if len(row) < 5 {
				continue
			}
			key, item := globalItem(row[0], pon, all)
			item.rxONU = parseOptical(row[2], -45, -1)
			item.txONU = parseOptical(row[3], -10, 10)
			item.rxOLT = parseOptical(row[4], -45, 10)
			all[key] = item
		}
	}
	now := time.Now().UTC()
	out := make([]OLTSample, 0, len(all))
	for _, item := range all {
		if item.status != "online" {
			item.rxONU = nil
			item.txONU = nil
			item.rxOLT = nil
		}
		out = append(out, OLTSample{At: now, OLTID: "global", Vendor: "Global/VSOL", PON: item.pon, ONU: item.onu,
			Serial: item.serial, Status: item.status, RawStatus: item.raw, RXONU: item.rxONU, TXONU: item.txONU,
			RXOLT: item.rxOLT, Reason: item.reason, Quality: "ok"})
	}
	return out, nil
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
	rows := globalRowRE.Split(string(body), -1)[1:]
	out := make([][]string, 0, len(rows))
	for _, row := range rows {
		cells := globalCellRE.FindAllStringSubmatch(globalEndRE.Split(row, 2)[0], -1)
		values := make([]string, 0, len(cells))
		for _, cell := range cells {
			text := globalTagRE.ReplaceAllString(cell[1], " ")
			text = strings.TrimSpace(strings.Join(strings.Fields(text), " "))
			text = html.UnescapeString(text)
			values = append(values, strings.TrimSpace(strings.Join(strings.Fields(text), " ")))
		}
		if len(values) > 0 && globalKeyRE.MatchString(values[0]) {
			out = append(out, values)
		}
	}
	return out
}

func globalItem(label string, fallback int, all map[string]*globalONU) (string, *globalONU) {
	key := globalKeyRE.FindString(label)
	match := globalNumRE.FindStringSubmatch(key)
	pon, onu := fallback, 0
	if len(match) == 3 {
		pon, _ = strconv.Atoi(match[1])
		onu, _ = strconv.Atoi(match[2])
	}
	item := all[key]
	if item == nil {
		item = &globalONU{pon: pon, onu: onu, status: "unknown"}
	}
	return key, item
}

func parseOptical(raw string, min, max float64) *float64 {
	raw = strings.TrimSpace(strings.TrimSuffix(raw, "dBm"))
	value, err := strconv.ParseFloat(raw, 64)
	if err != nil || value < min || value > max || value == 0 {
		return nil
	}
	return &value
}
