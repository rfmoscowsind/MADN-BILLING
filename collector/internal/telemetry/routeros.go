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
	u.Path = "/rest/ppp/active"
	q := url.Values{}
	q.Set("service", "pppoe")
	q.Set(".proplist", ".id,name,service,session-id,uptime,bytes")
	u.RawQuery = q.Encode()
	transport := &http.Transport{TLSClientConfig: tlsCfg, DisableCompression: true, MaxIdleConns: 2, MaxIdleConnsPerHost: 1, MaxConnsPerHost: 1, IdleConnTimeout: 30 * time.Second, MaxResponseHeaderBytes: 32 << 10}
	return &RouterReader{client: &http.Client{Transport: transport, Timeout: 30 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }},
		endpoint: u.String(), username: user, password: pass, key: append([]byte(nil), key...), countersVerified: c.CountersVerified}, nil
}

// Deliberately no POST or arbitrary RouterOS command fallback.
func (r *RouterReader) Poll(ctx context.Context, t Target) (Observation, error) {
	req, e := http.NewRequestWithContext(ctx, http.MethodGet, r.endpoint, nil)
	if e != nil {
		return Observation{}, errors.New("invalid RouterOS request")
	}
	req.SetBasicAuth(r.username, r.password)
	req.Header.Set("Accept", "application/json")
	resp, e := r.client.Do(req)
	if e != nil {
		return Observation{}, errors.New("RouterOS read unavailable")
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return Observation{}, errors.New("RouterOS read failed")
	}
	body, e := io.ReadAll(io.LimitReader(resp.Body, MaxSnapshotBytes+1))
	if e != nil || len(body) > MaxSnapshotBytes {
		return Observation{}, errors.New("RouterOS response too large or incomplete")
	}
	return r.normalize(t.Stream, normalizedTime(time.Now()), body)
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
		// Docs describe transmit/receive from router perspective; actual firmware
		// GET field availability and order must be proven before enabling counters.
		if r.countersVerified {
			pair := strings.Split(field("bytes"), "/")
			if len(pair) == 2 {
				d, u := unsigned(pair[0]), unsigned(pair[1])
				if d != nil && u != nil {
					session.DownloadBytes = d
					session.UploadBytes = u
				}
			}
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
