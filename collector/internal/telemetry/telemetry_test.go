package telemetry

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"
)

func ptr(n int64) *int64 { return &n }
func example(at time.Time) Snapshot {
	return Snapshot{
		Stream:      Stream{OrganizationID: 1, NASID: "00000000-0000-4000-8000-000000000001", Source: "routeros"},
		Observation: Observation{ObservedAt: at, State: "complete", Sessions: []Session{{SessionKey: "session-1", SubscriberKey: "subscriber-1", UptimeSeconds: ptr(60), DownloadBytes: ptr(1000), UploadBytes: ptr(200)}}},
		FreshnessMS: 90000, MaxGapMS: 90000,
	}
}
func check(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}
func TestCanonicalOrderAndIdentity(t *testing.T) {
	a := example(time.Now())
	a.Sessions = append(a.Sessions, Session{SessionKey: "session-0", SubscriberKey: "subscriber-0"})
	b := a
	b.Sessions = []Session{a.Sessions[1], a.Sessions[0]}
	_, _, ha, e := Canonical(a)
	check(t, e)
	_, _, hb, e := Canonical(b)
	check(t, e)
	if ha != hb {
		t.Fatal("order dependent digest")
	}
	b.OrganizationID = 2
	_, _, hb, e = Canonical(b)
	check(t, e)
	if ha == hb {
		t.Fatal("scope omitted from digest")
	}
	b = a
	b.Sessions = []Session{a.Sessions[0], a.Sessions[0]}
	if _, _, _, e = Canonical(b); e == nil {
		t.Fatal("duplicate accepted")
	}
	b = example(time.Now())
	b.Sessions[0].DownloadBytes = ptr(-1)
	if _, _, _, e = Canonical(b); e == nil {
		t.Fatal("negative accepted")
	}
	b = example(time.Now())
	b.State = "error"
	b.Reason = "timeout"
	if _, _, _, e = Canonical(b); e == nil {
		t.Fatal("error poll contains sessions")
	}
	b = example(time.Now())
	b.Sessions[0].UptimeSeconds = nil
	_, _, _, e = Canonical(b)
	check(t, e)
}
func TestStrictInput(t *testing.T) {
	for _, raw := range []string{"{} {}", "{\"organization_id\":1}", "{\"observed_at\":2}"} {
		var o Observation
		if Decode(strings.NewReader(raw), 100, &o) == nil {
			t.Fatalf("accepted %q", raw)
		}
	}
	var o Observation
	if Decode(strings.NewReader("{}"), 1, &o) == nil {
		t.Fatal("oversize accepted")
	}
}

type fakeSink struct {
	fail    bool
	polls   map[string]Snapshot
	calls   int
	lostAck bool
}

func (f *fakeSink) Ingest(_ context.Context, s Snapshot) error {
	f.calls++
	if f.fail {
		return errors.New("synthetic outage")
	}
	_, _, h, e := Canonical(s)
	if e != nil {
		return e
	}
	if f.polls == nil {
		f.polls = map[string]Snapshot{}
	}
	f.polls[h] = s
	if f.lostAck {
		f.lostAck = false
		return errors.New("synthetic lost acknowledgement")
	}
	return nil
}
func TestSpoolRecoveryAndCapacity(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "spool")
	s, e := OpenSpool(dir, MaxSnapshotBytes, 1)
	check(t, e)
	a := example(time.Now())
	check(t, s.Put(a))
	check(t, s.Put(a))
	if _, e = OpenSpool(dir, MaxSnapshotBytes, 1); e == nil {
		t.Fatal("second owner")
	}
	if !errors.Is(s.Put(example(a.ObservedAt.Add(time.Second))), ErrSpoolFull) {
		t.Fatal("capacity not enforced")
	}
	f := &fakeSink{fail: true}
	if _, e = s.Drain(context.Background(), f, 5); e == nil {
		t.Fatal("outage not surfaced")
	}
	n, _, e := s.Pending()
	check(t, e)
	if n != 1 {
		t.Fatal("lost pending item")
	}
	check(t, s.Close())
	s, e = OpenSpool(dir, MaxSnapshotBytes, 1)
	check(t, e)
	defer s.Close()
	f.fail = false
	f.lostAck = true
	if _, e = s.Drain(context.Background(), f, 5); e == nil {
		t.Fatal("lost ack not surfaced")
	}
	n, _, e = s.Pending()
	check(t, e)
	if n != 1 {
		t.Fatal("deleted before acknowledgement")
	}
	n, e = s.Drain(context.Background(), f, 5)
	check(t, e)
	if n != 1 || len(f.polls) != 1 {
		t.Fatal("replay")
	}
	n, _, e = s.Pending()
	check(t, e)
	if n != 0 {
		t.Fatal("not drained")
	}
}
func TestSpoolRejectsTamperedRecord(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "spool")
	s, e := OpenSpool(dir, MaxSnapshotBytes, 2)
	check(t, e)
	defer s.Close()
	a := example(time.Now())
	check(t, s.Put(a))
	entries, e := os.ReadDir(dir)
	check(t, e)
	for _, f := range entries {
		if strings.HasSuffix(f.Name(), ".json") {
			check(t, os.WriteFile(filepath.Join(dir, f.Name()), []byte("{}"), 0600))
		}
	}
	sink := &fakeSink{}
	if _, e = s.Drain(context.Background(), sink, 2); e == nil || sink.calls != 0 {
		t.Fatal("tampered item ingested")
	}
	n, _, e := s.Pending()
	check(t, e)
	if n != 1 {
		t.Fatal("tampered item silently removed")
	}
}

type adapterFunc func(context.Context, Target) (Observation, error)

func (f adapterFunc) Poll(c context.Context, t Target) (Observation, error) { return f(c, t) }
func configFor(t *testing.T, n int) Config {
	c := Config{Concurrency: 2, IntervalMS: 1000, PollTimeoutMS: 50, DrainTimeoutMS: 1000, SpoolDir: filepath.Join(t.TempDir(), "spool"), SpoolMaxBytes: MaxSnapshotBytes, SpoolMaxFiles: 20}
	for i := 0; i < n; i++ {
		c.Targets = append(c.Targets, Target{Stream: Stream{1, fmt.Sprintf("00000000-0000-4000-8000-%012d", i+1), "routeros"}, Fixture: "fixture", FreshnessMS: 3000, MaxGapMS: 3000})
	}
	return c
}
func TestBoundedPollingAndTimeout(t *testing.T) {
	c := configFor(t, 6)
	check(t, c.Validate())
	s, e := OpenSpool(c.SpoolDir, c.SpoolMaxBytes, c.SpoolMaxFiles)
	check(t, e)
	defer s.Close()
	var mu sync.Mutex
	active, peak := 0, 0
	adapter := adapterFunc(func(ctx context.Context, target Target) (Observation, error) {
		mu.Lock()
		active++
		if active > peak {
			peak = active
		}
		mu.Unlock()
		defer func() { mu.Lock(); active--; mu.Unlock() }()
		<-ctx.Done()
		return Observation{}, ctx.Err()
	})
	sink := &fakeSink{}
	result, e := RunCycle(context.Background(), c, adapter, s, sink)
	check(t, e)
	if peak != 2 || result.PollErrors != 6 || result.Queued != 6 || result.Replayed != 6 || len(sink.polls) != 6 {
		t.Fatalf("peak=%d stats=%+v", peak, result)
	}
	for _, p := range sink.polls {
		if p.State != "error" || p.Reason != "timeout" || len(p.Sessions) != 0 {
			t.Fatal("bad error observation")
		}
	}
	c.Targets = append(c.Targets, c.Targets[0])
	if c.Validate() == nil {
		t.Fatal("duplicate NAS accepted")
	}
}
func TestRepeatedFixtureDoesNotRefreshTimestamp(t *testing.T) {
	c := configFor(t, 1)
	a := example(time.Now().Add(-time.Hour))
	raw, e := json.Marshal(a.Observation)
	check(t, e)
	c.Targets[0].Fixture = filepath.Join(t.TempDir(), "fixture.json")
	check(t, os.WriteFile(c.Targets[0].Fixture, raw, 0600))
	s, e := OpenSpool(c.SpoolDir, c.SpoolMaxBytes, c.SpoolMaxFiles)
	check(t, e)
	defer s.Close()
	sink := &fakeSink{}
	for i := 0; i < 2; i++ {
		r, e := RunCycle(context.Background(), c, FixtureAdapter{}, s, sink)
		check(t, e)
		if r.Replayed != 1 || r.PollErrors != 0 {
			t.Fatalf("%+v", r)
		}
	}
	if len(sink.polls) != 1 {
		t.Fatal("replay refreshed timestamp")
	}
}
func TestBackoffBound(t *testing.T) {
	c := configFor(t, 1)
	for i := 0; i < 10; i++ {
		d := Delay(c, i)
		base := time.Second * time.Duration(1<<min(i, 3))
		if d < base || d > base+base/10 {
			t.Fatal(d)
		}
	}
}
func TestDatabaseGuard(t *testing.T) {
	for _, dsn := range []string{"", "dbname=madn_test host=/tmp", "dbname=madn_telemetry host=127.0.0.1 sslmode=disable", "dbname=madn_telemetry host=127.0.0.1 sslmode=require"} {
		p, e := OpenPostgres(context.Background(), dsn)
		if e == nil {
			p.Close()
			t.Fatal("unsafe DSN accepted")
		}
	}
}
func BenchmarkCanonical5000(b *testing.B) {
	a := example(time.Now())
	a.Sessions = nil
	for i := 0; i < 5000; i++ {
		a.Sessions = append(a.Sessions, Session{SessionKey: fmt.Sprintf("session-%d", i), SubscriberKey: fmt.Sprintf("subscriber-%d", i), UptimeSeconds: ptr(60), DownloadBytes: ptr(1000), UploadBytes: ptr(200)})
	}
	b.ResetTimer()
	b.ReportAllocs()
	for i := 0; i < b.N; i++ {
		if _, _, _, e := Canonical(a); e != nil {
			b.Fatal(e)
		}
	}
}
