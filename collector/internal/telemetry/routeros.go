package telemetry

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/url"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"
)

type RouterReader struct {
	client             *http.Client
	endpoint           string
	username, password string
	key                []byte
	countersVerified   bool
}

func routerOrigin(origin string) (*url.URL, error) {
	u, e := url.Parse(origin)
	if e != nil || u.Scheme != "https" || u.Hostname() == "" || u.User != nil || u.Opaque != "" || u.RawQuery != "" || u.ForceQuery || u.Fragment != "" || (u.Path != "" && u.Path != "/") || u.RawPath != "" {
		return nil, errors.New("RouterOS origin must be HTTPS origin without credentials/path/query")
	}
	return u, nil
}
func NewRouterReader(c RouterTarget, key []byte) (*RouterReader, error) {
	u, e := routerOrigin(c.Origin)
	if e != nil {
		return nil, e
	}
	if len(key) != 32 || !envPattern.MatchString(c.UsernameEnv) || !envPattern.MatchString(c.PasswordEnv) {
		return nil, errors.New("invalid RouterOS credential reference")
	}
	user, pass := os.Getenv(c.UsernameEnv), os.Getenv(c.PasswordEnv)
	if user == "" || pass == "" || strings.Contains(user, ":") {
		return nil, errors.New("RouterOS credentials unavailable")
	}
	tlsCfg := &tls.Config{MinVersion: tls.VersionTLS12}
	if c.CAFile != "" {
		f, e := os.Open(c.CAFile)
		if e != nil {
			return nil, errors.New("RouterOS CA unavailable")
		}
		b, e := io.ReadAll(io.LimitReader(f, (1<<20)+1))
		f.Close()
		if e != nil || len(b) > 1<<20 {
			return nil, errors.New("RouterOS CA invalid")
		}
		roots := x509.NewCertPool()
		if !roots.AppendCertsFromPEM(b) {
			return nil, errors.New("RouterOS CA invalid")
		}
		tlsCfg.RootCAs = roots
	}
	u.Path, u.RawQuery = "", ""
	transport := &http.Transport{TLSClientConfig: tlsCfg, DisableCompression: true, MaxIdleConns: 2, MaxIdleConnsPerHost: 1, MaxConnsPerHost: 1, IdleConnTimeout: 30 * time.Second, MaxResponseHeaderBytes: 32 << 10}
	return &RouterReader{client: &http.Client{Transport: transport, Timeout: 30 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }},
		endpoint: u.String(), username: user, password: pass, key: append([]byte(nil), key...), countersVerified: c.CountersVerified}, nil
}

// Deliberately no POST or arbitrary RouterOS command fallback.
func (r *RouterReader) get(ctx context.Context, path, proplist string) ([]byte, error) {
	u, err := url.Parse(r.endpoint)
	if err != nil {
		return nil, errors.New("invalid RouterOS request")
	}
	u.Path = "/rest/" + path
	q := url.Values{}
	q.Set(".proplist", proplist)
	if path == "ppp/active" {
		q.Set("service", "pppoe")
	}
	u.RawQuery = q.Encode()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, u.String(), nil)
	if err != nil {
		return nil, errors.New("invalid RouterOS request")
	}
	req.SetBasicAuth(r.username, r.password)
	req.Header.Set("Accept", "application/json")
	resp, err := r.client.Do(req)
	if err != nil {
		return nil, errors.New("RouterOS read unavailable")
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, errors.New("RouterOS read failed")
	}
	body, err := io.ReadAll(io.LimitReader(resp.Body, MaxSnapshotBytes+1))
	if err != nil || len(body) > MaxSnapshotBytes {
		return nil, errors.New("RouterOS response too large or incomplete")
	}
	return body, nil
}

func (r *RouterReader) Poll(ctx context.Context, t Target) (Observation, error) {
	activeBefore, err := r.get(ctx, "ppp/active", "name,service,session-id,uptime")
	if err != nil {
		return Observation{}, err
	}
	interfacesBefore, err := r.get(ctx, "interface", ".id,name,type,dynamic,running,rx-byte,tx-byte")
	if err != nil {
		return Observation{}, err
	}
	interfacesAfter, err := r.get(ctx, "interface", ".id,name,type,dynamic,running,rx-byte,tx-byte")
	if err != nil {
		return Observation{}, err
	}
	activeAfter, err := r.get(ctx, "ppp/active", "name,service,session-id,uptime")
	if err != nil {
		return Observation{}, err
	}
	body, err := mergeRouterInterfaceCounters(activeBefore, interfacesBefore, interfacesAfter, activeAfter)
	if err != nil {
		return Observation{}, err
	}
	observation, err := r.normalize(t.Stream, normalizedTime(time.Now()), body)
	if err != nil {
		return Observation{}, err
	}
	if !r.countersVerified {
		for i := range observation.Sessions {
			observation.Sessions[i].DownloadBytes = nil
			observation.Sessions[i].UploadBytes = nil
		}
	}
	return observation, nil
}

func mergeRouterInterfaceCounters(activeBefore, interfaceBefore, interfaceAfter, activeAfter []byte) ([]byte, error) {
	var before, after, ib, ia []map[string]json.RawMessage
	for _, x := range []struct {
		body []byte
		rows *[]map[string]json.RawMessage
	}{{activeBefore, &before}, {activeAfter, &after}, {interfaceBefore, &ib}, {interfaceAfter, &ia}} {
		if json.Unmarshal(x.body, x.rows) != nil || *x.rows == nil || len(*x.rows) > MaxSessions {
			return nil, errors.New("invalid RouterOS response list")
		}
		for _, row := range *x.rows {
			if row == nil {
				return nil, errors.New("invalid RouterOS response row")
			}
		}
	}
	active := map[string]map[string]json.RawMessage{}
	for _, row := range after {
		if routerText(row, "service") == "pppoe" {
			key := routerSessionIdentity(routerText(row, "name"), routerText(row, "session-id"))
			if key == "" || active[key] != nil {
				return nil, errors.New("duplicate or incomplete RouterOS session")
			}
			active[key] = row
		}
	}
	if len(active) != routerPPPCount(before) {
		return nil, errors.New("RouterOS session changed during read")
	}
	for _, row := range before {
		if routerText(row, "service") != "pppoe" {
			continue
		}
		name, sid := routerText(row, "name"), routerText(row, "session-id")
		end := active[routerSessionIdentity(name, sid)]
		up, up2 := routerUptime(routerText(row, "uptime")), routerUptime(routerText(end, "uptime"))
		if end == nil || routerText(end, "name") != name || routerText(end, "session-id") != sid || up == nil || up2 == nil || *up2 < *up {
			return nil, errors.New("RouterOS session changed during read")
		}
		ifacesBefore, nBefore := routerInterfaceByName(ib, "<pppoe-"+name+">")
		if nBefore == 0 {
			ifacesBefore, nBefore = routerInterfaceByName(ib, name)
		}
		ifacesAfter, nAfter := routerInterfaceByName(ia, "<pppoe-"+name+">")
		if nAfter == 0 {
			ifacesAfter, nAfter = routerInterfaceByName(ia, name)
		}
		db, dbok := routerBool(ifacesBefore, "dynamic")
		da, daok := routerBool(ifacesAfter, "dynamic")
		rb, rbok := routerBool(ifacesBefore, "running")
		ra, raok := routerBool(ifacesAfter, "running")
		tx0, tx0ok := routerCounter(ifacesBefore, "tx-byte")
		rx0, rx0ok := routerCounter(ifacesBefore, "rx-byte")
		tx1, tx1ok := routerCounter(ifacesAfter, "tx-byte")
		rx1, rx1ok := routerCounter(ifacesAfter, "rx-byte")
		if nBefore != 1 || nAfter != 1 || !validIdentity(routerText(ifacesBefore, ".id")) || routerText(ifacesBefore, ".id") != routerText(ifacesAfter, ".id") || routerText(ifacesBefore, "type") != "pppoe-in" || routerText(ifacesAfter, "type") != "pppoe-in" || !dbok || !db || !daok || !da || !rbok || !rb || !raok || !ra || !tx0ok || !rx0ok || !tx1ok || !rx1ok || *tx1 < *tx0 || *rx1 < *rx0 {
			return nil, errors.New("RouterOS PPP interface counters unavailable or discontinuous")
		}
		// PPP active does not expose .id on all RouterOS releases. The dynamic
		// interface ID is the generation-bound session identity used downstream.
		row[".id"] = ifacesAfter[".id"]
		value, _ := json.Marshal(strconv.FormatInt(*tx1, 10) + "/" + strconv.FormatInt(*rx1, 10))
		row["bytes"] = value
	}
	return json.Marshal(before)
}

func routerSessionIdentity(name, sid string) string {
	if !validIdentity(name) || !validIdentity(sid) {
		return ""
	}
	b, _ := json.Marshal([]string{name, sid})
	return string(b)
}

func routerPPPCount(rows []map[string]json.RawMessage) int {
	n := 0
	for _, r := range rows {
		if routerText(r, "service") == "pppoe" {
			n++
		}
	}
	return n
}
func routerInterfaceByName(rows []map[string]json.RawMessage, name string) (map[string]json.RawMessage, int) {
	var found map[string]json.RawMessage
	n := 0
	for _, r := range rows {
		if routerText(r, "name") == name {
			found = r
			n++
		}
	}
	return found, n
}
func routerText(row map[string]json.RawMessage, name string) string {
	var s string
	_ = json.Unmarshal(row[name], &s)
	return s
}
func routerBool(row map[string]json.RawMessage, name string) (bool, bool) {
	raw := row[name]
	if len(raw) == 0 {
		return false, false
	}
	var b bool
	if json.Unmarshal(raw, &b) == nil {
		return b, true
	}
	var s string
	if json.Unmarshal(raw, &s) == nil && (s == "true" || s == "false") {
		return s == "true", true
	}
	return false, false
}
func routerCounter(row map[string]json.RawMessage, name string) (*int64, bool) {
	var s string
	if len(row[name]) == 0 || json.Unmarshal(row[name], &s) != nil {
		return nil, false
	}
	n := unsigned(s)
	return n, n != nil
}

func (r *RouterReader) normalize(stream Stream, at time.Time, body []byte) (Observation, error) {
	var rows []map[string]json.RawMessage
	if e := json.Unmarshal(body, &rows); e != nil || rows == nil || len(rows) > MaxSessions {
		return Observation{}, errors.New("invalid RouterOS active list")
	}
	o := Observation{ObservedAt: at, State: "complete"}
	seen := map[string]bool{}
	for _, row := range rows {
		field := func(name string) string { var s string; _ = json.Unmarshal(row[name], &s); return s }
		name, service, sid, id := field("name"), field("service"), field("session-id"), field(".id")
		if service != "" && service != "pppoe" {
			continue
		}
		if service != "pppoe" || !validIdentity(name) || !validIdentity(sid) || !validIdentity(id) {
			o.State = "partial"
			o.Reason = "incomplete"
			continue
		}
		session := Session{SessionKey: opaque(r.key, stream, "router-session", name, sid, id), SubscriberKey: opaque(r.key, stream, "subscriber", name),
			UptimeSeconds: routerUptime(field("uptime"))}
		if seen[session.SessionKey] {
			return Observation{}, errors.New("duplicate RouterOS session")
		}
		seen[session.SessionKey] = true
		pair := strings.Split(field("bytes"), "/")
		if len(pair) == 2 {
			d, u := unsigned(pair[0]), unsigned(pair[1])
			if d != nil && u != nil {
				session.DownloadBytes, session.UploadBytes = d, u
			} else {
				o.State, o.Reason = "partial", "incomplete"
			}
		} else {
			o.State, o.Reason = "partial", "incomplete"
		}
		o.Sessions = append(o.Sessions, session)
	}
	return o, nil
}

var rosDuration = regexp.MustCompile("^(?:([0-9]+)w)?(?:([0-9]+)d)?(?:([0-9]+)h)?(?:([0-9]+)m)?(?:([0-9]+)s)?$")
var rosClock = regexp.MustCompile("^(?:([0-9]+)w)?(?:([0-9]+)d)?([0-9]+):([0-9]{2}):([0-9]{2})$")

func routerUptime(s string) *int64 {
	if s == "" || len(s) > 64 {
		return nil
	}
	match := rosDuration.FindStringSubmatch(s)
	if match == nil {
		match = rosClock.FindStringSubmatch(s)
	}
	if match == nil {
		return nil
	}
	var total int64
	multipliers := []int64{604800, 86400, 3600, 60, 1}
	for i, v := range match[1:] {
		if v == "" {
			continue
		}
		n, e := strconv.ParseInt(v, 10, 64)
		if e != nil || n > 3155760000/multipliers[i] {
			return nil
		}
		if i >= 3 && n >= 60 && strings.Contains(s, ":") {
			return nil
		}
		total += n * multipliers[i]
		if total > 3155760000 {
			return nil
		}
	}
	return &total
}
