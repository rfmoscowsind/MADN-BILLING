package telemetry

import (
	"context"
	"crypto/tls"
	"encoding/base64"
	"encoding/pem"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/jackc/pgx/v5"
)

func qaKey() []byte { return []byte("synthetic-key-32-bytes-123456789") }
func routerTestCA(t *testing.T, server *httptest.Server) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "ca.pem")
	check(t, os.WriteFile(path, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: server.Certificate().Raw}), 0600))
	return path
}
func TestRouterReadOnlyTLSAndDirection(t *testing.T) {
	t.Setenv("QA_ROUTER_USER", "fixture-user")
	t.Setenv("QA_ROUTER_PASSWORD", "fixture-password")
	var requests atomic.Int32
	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests.Add(1)
		u, p, ok := r.BasicAuth()
		if r.Method != "GET" || r.URL.Path != "/rest/ppp/active" || r.URL.Query().Get("service") != "pppoe" || r.URL.Query().Get(".proplist") != ".id,name,service,session-id,uptime,bytes" || !ok || u != "fixture-user" || p != "fixture-password" {
			t.Error("unexpected RouterOS request")
			w.WriteHeader(400)
			return
		}
		fmt.Fprint(w, "[{\".id\":\"*1\",\"name\":\"qa/raw subscriber\",\"service\":\"pppoe\",\"session-id\":\"S1\",\"uptime\":\"1w2d03:04:05\",\"bytes\":\"9000/500\"},{\".id\":\"*2\",\"name\":\"not-pppoe\",\"service\":\"l2tp\",\"session-id\":\"S2\"}]")
	}))
	defer server.Close()
	ca := routerTestCA(t, server)
	target := Target{Stream: example(time.Now()).Stream}
	cfg := RouterTarget{Origin: server.URL, UsernameEnv: "QA_ROUTER_USER", PasswordEnv: "QA_ROUTER_PASSWORD", CAFile: ca, CountersVerified: true}
	reader, e := NewRouterReader(cfg, qaKey())
	check(t, e)
	defer reader.client.CloseIdleConnections()
	a, e := reader.Poll(context.Background(), target)
	check(t, e)
	if a.State != "complete" || len(a.Sessions) != 1 {
		t.Fatal("invalid session list")
	}
	row := a.Sessions[0]
	if !same(row.DownloadBytes, ptr(9000)) || !same(row.UploadBytes, ptr(500)) || !same(row.UptimeSeconds, ptr(788645)) {
		t.Fatalf("counter or uptime normalization failed")
	}
	if len(row.SessionKey) != 64 || len(row.SubscriberKey) != 64 || strings.Contains(row.SubscriberKey, "subscriber") {
		t.Fatal("raw identity persisted")
	}
	b, e := reader.Poll(context.Background(), target)
	check(t, e)
	if b.Sessions[0].SessionKey != row.SessionKey {
		t.Fatal("session identity unstable")
	}
	other := target
	other.OrganizationID = 2
	b, e = reader.Poll(context.Background(), other)
	check(t, e)
	if b.Sessions[0].SubscriberKey == row.SubscriberKey || b.Sessions[0].SessionKey == row.SessionKey {
		t.Fatal("identity crosses tenant scope")
	}
	cfg.CountersVerified = false
	reader2, e := NewRouterReader(cfg, qaKey())
	check(t, e)
	defer reader2.client.CloseIdleConnections()
	b, e = reader2.Poll(context.Background(), target)
	check(t, e)
	if b.Sessions[0].DownloadBytes != nil || b.Sessions[0].UploadBytes != nil {
		t.Fatal("unverified counters emitted")
	}
	cfg.CAFile = ""
	unknown, e := NewRouterReader(cfg, qaKey())
	check(t, e)
	defer unknown.client.CloseIdleConnections()
	if _, e = unknown.Poll(context.Background(), target); e == nil {
		t.Fatal("untrusted TLS accepted")
	}
	if requests.Load() != 4 {
		t.Fatal("untrusted certificate reached application")
	}
}

func TestRouterRejectsUnsafeOriginAndRedirect(t *testing.T) {
	t.Setenv("QA_ROUTER_USER", "qa")
	t.Setenv("QA_ROUTER_PASSWORD", "fixture")
	for _, origin := range []string{"http://127.0.0.1", "https://qa:password@example.invalid", "https://example.invalid/rest", "https://example.invalid?foo=bar", "https://example.invalid/#frag"} {
		if _, e := NewRouterReader(RouterTarget{Origin: origin, UsernameEnv: "QA_ROUTER_USER", PasswordEnv: "QA_ROUTER_PASSWORD"}, qaKey()); e == nil {
			t.Fatal("unsafe origin accepted")
		}
	}
	var reached atomic.Bool
	destination := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { reached.Store(true); w.WriteHeader(200) }))
	defer destination.Close()
	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, destination.URL, http.StatusTemporaryRedirect)
	}))
	defer server.Close()
	reader, e := NewRouterReader(RouterTarget{Origin: server.URL, CAFile: routerTestCA(t, server), UsernameEnv: "QA_ROUTER_USER", PasswordEnv: "QA_ROUTER_PASSWORD"}, qaKey())
	check(t, e)
	defer reader.client.CloseIdleConnections()
	if _, e = reader.Poll(context.Background(), Target{Stream: example(time.Now()).Stream}); e == nil || reached.Load() {
		t.Fatal("redirect accepted")
	}
	tr := reader.client.Transport.(*http.Transport)
	if tr.TLSClientConfig.InsecureSkipVerify || tr.TLSClientConfig.MinVersion < tls.VersionTLS12 {
		t.Fatal("unsafe TLS settings")
	}
}
func TestRouterMalformedPartialMissingAndOverflow(t *testing.T) {
	a := &RouterReader{key: qaKey(), countersVerified: true}
	stream := example(time.Now()).Stream
	at := time.Now()
	for _, body := range []string{"null", "{}", "{\"error\":400}", "[", "[null,null]"} {
		o, e := a.normalize(stream, at, []byte(body))
		if e == nil && o.State != "partial" {
			t.Fatalf("invalid list accepted %s", body)
		}
	}
	o, e := a.normalize(stream, at, []byte("[{\"service\":\"pppoe\",\"name\":\"qa\",\".id\":\"*1\",\"session-id\":\"S1\",\"uptime\":\"bad\",\"bytes\":\"9223372036854775808/1\"},{\"service\":\"pppoe\",\"name\":\"missing-session\"}]"))
	check(t, e)
	if o.State != "partial" || len(o.Sessions) != 1 || o.Sessions[0].DownloadBytes != nil || o.Sessions[0].UploadBytes != nil || o.Sessions[0].UptimeSeconds != nil {
		t.Fatal("fabricated values")
	}
	valid := "{\"service\":\"pppoe\",\"name\":\"qa\",\".id\":\"*1\",\"session-id\":\"S1\"}"
	if _, e = a.normalize(stream, at, []byte("["+valid+","+valid+"]")); e == nil {
		t.Fatal("duplicate session accepted")
	}
	for in, want := range map[string]int64{"0s": 0, "2d3h4m5s": 183845, "00:01:30": 90, "1w2d03:04:05": 788645} {
		if !same(routerUptime(in), ptr(want)) {
			t.Fatalf("duration %s", in)
		}
	}
	for _, in := range []string{"", "-2s", "02:99:00", "999999999999999999999h", "1d-5s"} {
		if routerUptime(in) != nil {
			t.Fatalf("invalid duration %s", in)
		}
	}
}
func TestReaderOptInAndSourceGuard(t *testing.T) {
	c := configFor(t, 1)
	c.Targets[0].Router = &RouterTarget{Origin: "https://qa.invalid", UsernameEnv: "QA_ROUTER_USER", PasswordEnv: "QA_ROUTER_PASSWORD"}
	if c.Validate() == nil {
		t.Fatal("two readers allowed")
	}
	c.Targets[0].Fixture = ""
	check(t, c.Validate())
	if _, e := NewReaders(c, false); e == nil {
		t.Fatal("implicit live read allowed")
	}
	t.Setenv("MADN_TELEMETRY_ID_KEY", "invalid")
	if _, e := NewReaders(c, true); e == nil {
		t.Fatal("invalid identity key")
	}
	t.Setenv("MADN_TELEMETRY_ID_KEY", base64.StdEncoding.EncodeToString(qaKey()))
	t.Setenv("QA_ROUTER_USER", "qa")
	t.Setenv("QA_ROUTER_PASSWORD", "fixture")
	r, e := NewReaders(c, true)
	check(t, e)
	r.Close()
	c.Targets[0].Source = "radius"
	if c.Validate() == nil {
		t.Fatal("reader source mismatch")
	}
	for _, addr := range []string{"192.0.2.0/24", "0.0.0.0", "::1", "224.0.0.1"} {
		if _, e := NewRadiusReader(RadiusTarget{DSNEnv: "QA_RADIUS_DSN", NASAddress: addr}, qaKey()); e == nil {
			t.Fatal("invalid source scope")
		}
	}
	for _, dsn := range []string{"", "host=127.0.0.1 dbname=radius sslmode=disable", "host=/tmp dbname=madn_telemetry_test"} {
		t.Setenv("QA_RADIUS_DSN", dsn)
		if _, e := NewRadiusReader(RadiusTarget{DSNEnv: "QA_RADIUS_DSN", NASAddress: "192.0.2.1"}, qaKey()); e == nil {
			t.Fatal("unsafe RADIUS DSN")
		}
	}
}

func TestRadiusSyntheticReadOnlyIntegration(t *testing.T) {
	dsn := os.Getenv("MADN_RADIUS_TEST_DSN")
	admin := os.Getenv("MADN_RADIUS_TEST_ADMIN_DSN")
	if dsn == "" || admin == "" {
		t.Skip("fresh isolated accounting fixture DB not configured")
	}
	cfg, e := pgx.ParseConfig(admin)
	check(t, e)
	if cfg.Database != "madn_radius_test" {
		t.Fatal("refusing non-test source")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	conn, e := pgx.ConnectConfig(ctx, cfg)
	check(t, e)
	defer conn.Close(ctx)
	var n int
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM public.radacct").Scan(&n))
	if n != 0 {
		t.Fatal("fresh synthetic source required")
	}
	start := time.Now().UTC().Truncate(time.Microsecond).Add(-time.Minute)
	updated := start.Add(30 * time.Second)
	// Exact NAS scoping, stopped records excluded, missing timestamp not refreshed.
	_, e = conn.Exec(ctx, "INSERT INTO public.radacct(acctuniqueid,acctsessionid,username,nasipaddress,acctstarttime,acctupdatetime,acctstoptime,acctsessiontime,acctinputoctets,acctoutputoctets) VALUES ('a','sess-a','qa-private-name','192.0.2.1',$1,$2,NULL,30,123,456),('b','sess-b','qa-other-nas','192.0.2.2',$1,$2,NULL,30,100,200),('c','sess-c','qa-stopped','192.0.2.1',$1,$2,$2,30,100,200),('d','sess-d','qa-missing-update','192.0.2.1',$1,NULL,NULL,30,100,200)", start, updated)
	check(t, e)
	t.Setenv("QA_RADIUS_DSN", dsn)
	stream := example(time.Now()).Stream
	stream.Source = "radius"
	target := Target{Stream: stream}
	config := RadiusTarget{DSNEnv: "QA_RADIUS_DSN", NASAddress: "192.0.2.1", CountersVerified: true}
	reader, e := NewRadiusReader(config, qaKey())
	check(t, e)
	o, e := reader.Poll(ctx, target)
	check(t, e)
	if o.State != "complete" || len(o.Sessions) != 2 {
		t.Fatalf("scoping failure: %s %d", o.State, len(o.Sessions))
	}
	var found bool
	for _, r := range o.Sessions {
		if r.SubscriberKey == opaque(qaKey(), stream, "subscriber", "qa-private-name") {
			if !same(r.UploadBytes, ptr(123)) || !same(r.DownloadBytes, ptr(456)) || r.SampledAt == nil || !r.SampledAt.Equal(updated) || r.StartedAt == nil || !r.StartedAt.Equal(start) {
				t.Fatal("bad accounting evidence")
			}
			found = true
		} else if r.SampledAt != nil || r.UploadBytes != nil || r.DownloadBytes != nil {
			t.Fatal("missing source update fabricated")
		}
	}
	if !found {
		t.Fatal("accounting row not found")
	}
	config.CountersVerified = false
	unverified, e := NewRadiusReader(config, qaKey())
	check(t, e)
	u, e := unverified.Poll(ctx, target)
	check(t, e)
	for _, r := range u.Sessions {
		if r.UploadBytes != nil || r.DownloadBytes != nil {
			t.Fatal("unverified counters")
		}
	}
	// Even direct credentials used by collector are SELECT-only.
	w, e := pgx.Connect(ctx, dsn)
	check(t, e)
	defer w.Close(ctx)
	if _, e = w.Exec(ctx, "UPDATE public.radacct SET acctinputoctets=0 WHERE false"); e == nil {
		t.Fatal("RADIUS reader has write permission")
	}
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM public.radacct").Scan(&n))
	if n != 4 {
		t.Fatal("source rows changed")
	}
}
