package telemetry

import (
	"context"
	"errors"
	"fmt"
	"github.com/jackc/pgx/v5"
	"os"
	"testing"
	"time"
)

func TestPostgresSyntheticIntegration(t *testing.T) {
	dsn := os.Getenv("MADN_TELEMETRY_TEST_DSN")
	admin := os.Getenv("MADN_TELEMETRY_TEST_ADMIN_DSN")
	if dsn == "" || admin == "" {
		t.Skip("fresh isolated telemetry DB not configured")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 40*time.Second)
	defer cancel()
	cfg, e := pgx.ParseConfig(admin)
	check(t, e)
	if cfg.Database != "madn_telemetry_test" {
		t.Fatal("refusing non-test DB")
	}
	conn, e := pgx.ConnectConfig(ctx, cfg)
	check(t, e)
	defer conn.Close(ctx)
	var count int
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM telemetry.polls").Scan(&count))
	if count != 0 {
		t.Fatal("test database must be empty")
	}
	p, e := OpenPostgres(ctx, dsn)
	check(t, e)
	defer p.Close()
	// First, out-of-order, replay, missing, counter reset, unknown, and source scope.
	at := time.Now().UTC().Truncate(time.Microsecond).Add(-10 * time.Minute)
	a := example(at)
	put := func(s Snapshot) { t.Helper(); check(t, p.Ingest(ctx, s)) }
	put(a)
	put(a)
	b := example(at.Add(30 * time.Second))
	b.Sessions[0].UptimeSeconds = ptr(90)
	b.Sessions[0].DownloadBytes = ptr(1800)
	b.Sessions[0].UploadBytes = ptr(300)
	c := example(at.Add(60 * time.Second))
	c.Sessions[0].UptimeSeconds = ptr(120)
	c.Sessions[0].DownloadBytes = ptr(2500)
	c.Sessions[0].UploadBytes = ptr(400)
	put(c)
	put(b)
	put(c)
	changed := b
	changed.Sessions = append([]Session{}, b.Sessions...)
	changed.Sessions[0].DownloadBytes = ptr(999)
	if !errors.Is(p.Ingest(ctx, changed), ErrConflict) {
		t.Fatal("conflicting replay accepted")
	}
	query := func(s Snapshot, want string, down, up *int64) {
		t.Helper()
		var q string
		var d, u *int64
		check(t, conn.QueryRow(ctx, "SELECT quality,download_delta_bytes,upload_delta_bytes FROM telemetry.session_intervals WHERE organization_id=$1 AND nas_id=$2 AND source=$3 AND observed_at=$4", s.OrganizationID, s.NASID, s.Source, s.ObservedAt).Scan(&q, &d, &u))
		if q != want || !same(d, down) || !same(u, up) {
			t.Fatalf("quality=%s want=%s deltas=%v/%v", q, want, d, u)
		}
	}
	query(a, "first", nil, nil)
	query(b, "ok", ptr(800), ptr(100))
	query(c, "ok", ptr(700), ptr(100))
	failed := example(at.Add(90 * time.Second))
	failed.State = "error"
	failed.Reason = "timeout"
	failed.Sessions = nil
	put(failed)
	d := example(at.Add(120 * time.Second))
	d.Sessions[0].UptimeSeconds = ptr(180)
	d.Sessions[0].DownloadBytes = ptr(3100)
	put(d)
	query(d, "gap", nil, nil)
	reset := example(at.Add(150 * time.Second))
	put(reset)
	query(reset, "reset", nil, nil)
	unknown := example(at.Add(180 * time.Second))
	unknown.Sessions[0].UptimeSeconds = nil
	put(unknown)
	query(unknown, "unknown", nil, nil)
	empty := example(at.Add(210 * time.Second))
	empty.Sessions = nil
	put(empty)
	reappear := example(at.Add(240 * time.Second))
	put(reappear)
	query(reappear, "gap", nil, nil)
	longGap := example(at.Add(400 * time.Second))
	put(longGap)
	query(longGap, "gap", nil, nil)
	other := a
	other.Source = "radius"
	put(other)
	query(other, "first", nil, nil)
	other = a
	other.OrganizationID = 2
	put(other)
	query(other, "first", nil, nil)
	var status, fresh string
	check(t, conn.QueryRow(ctx, "SELECT observation_status,freshness FROM telemetry.latest_poll WHERE organization_id=1 AND source='routeros'").Scan(&status, &fresh))
	if status != "unknown" || fresh != "stale" {
		t.Fatalf("%s %s", status, fresh)
	}
	now := time.Now().UTC().Truncate(time.Microsecond)
	current := example(now)
	put(current)
	check(t, conn.QueryRow(ctx, "SELECT observation_status FROM telemetry.latest_poll WHERE organization_id=1 AND source='routeros'").Scan(&status))
	if status != "observed" {
		t.Fatal(status)
	}
	partial := example(now.Add(time.Microsecond))
	partial.State = "partial"
	partial.Reason = "incomplete"
	put(partial)
	check(t, conn.QueryRow(ctx, "SELECT observation_status FROM telemetry.latest_poll WHERE organization_id=1 AND source='routeros'").Scan(&status))
	if status != "unknown" {
		t.Fatal(status)
	}
	// RADIUS poll time differs from accounting sample time. Repeated interim
	// reads must not fabricate zero-traffic intervals or shift sample time.
	r1 := example(at)
	r1.OrganizationID = 4
	r1.Source = "radius"
	stamp := at.Add(-30 * time.Second)
	started := at.Add(-time.Minute)
	r1.Sessions[0].SampledAt = &stamp
	r1.Sessions[0].StartedAt = &started
	put(r1)
	query(r1, "first", nil, nil)
	clone := func(s Snapshot, at time.Time) Snapshot {
		s.ObservedAt = at
		s.Sessions = append([]Session{}, s.Sessions...)
		return s
	}
	r2 := clone(r1, at.Add(10*time.Second))
	put(r2)
	query(r2, "repeat", nil, nil)
	r3 := clone(r1, at.Add(40*time.Second))
	nextStamp := at.Add(30 * time.Second)
	r3.Sessions[0].SampledAt = &nextStamp
	r3.Sessions[0].DownloadBytes = ptr(2000)
	r3.Sessions[0].UploadBytes = ptr(300)
	r3.Sessions[0].UptimeSeconds = ptr(120)
	put(r3)
	query(r3, "ok", ptr(1000), ptr(100))
	var seconds float64
	check(t, conn.QueryRow(ctx, "SELECT interval_seconds FROM telemetry.session_intervals WHERE organization_id=4 AND source='radius' AND observed_at=$1", r3.ObservedAt).Scan(&seconds))
	if seconds != 60 {
		t.Fatalf("interim period got %f, want 60", seconds)
	}
	r4 := clone(r3, at.Add(50*time.Second))
	r4.Sessions[0].DownloadBytes = ptr(2100)
	put(r4)
	query(r4, "unknown", nil, nil)
	r5 := clone(r3, at.Add(130*time.Second))
	put(r5)
	query(r5, "unknown", nil, nil)
	r6 := clone(r5, at.Add(140*time.Second))
	r6.Sessions[0].SampledAt = nil
	put(r6)
	query(r6, "unknown", nil, nil)
	// Force a row-level error after poll insertion; transaction must roll back.
	_, e = conn.Exec(ctx, "ALTER TABLE telemetry.session_samples ADD CONSTRAINT qa_reject CHECK (subscriber_key <> 'reject-qa')")
	check(t, e)
	bad := example(now.Add(time.Second))
	bad.Sessions[0].SubscriberKey = "reject-qa"
	if e = p.Ingest(ctx, bad); e == nil {
		t.Fatal("expected COPY failure")
	}
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM telemetry.polls WHERE observed_at=$1", bad.ObservedAt).Scan(&count))
	if count != 0 {
		t.Fatal("partial transaction")
	}
	_, e = conn.Exec(ctx, "ALTER TABLE telemetry.session_samples DROP CONSTRAINT qa_reject")
	check(t, e)
	// 5,000 synthetic samples; measure the actual COPY, not live device capacity.
	load := example(now.Add(2 * time.Second))
	load.Stream.OrganizationID = 3
	load.Sessions = nil
	for i := 0; i < 5000; i++ {
		load.Sessions = append(load.Sessions, Session{SessionKey: fmt.Sprintf("session-%d", i), SubscriberKey: fmt.Sprintf("subscriber-%d", i), UptimeSeconds: ptr(60), DownloadBytes: ptr(1000), UploadBytes: ptr(200)})
	}
	start := time.Now()
	put(load)
	elapsed := time.Since(start)
	put(load)
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM telemetry.session_samples WHERE organization_id=3").Scan(&count))
	if count != 5000 {
		t.Fatal(count)
	}
	t.Logf("synthetic COPY 5000 sessions: %s (single snapshot, not sustained load)", elapsed)
	// Production-like ingest role cannot change or delete history.
	w, e := pgx.Connect(ctx, dsn)
	check(t, e)
	defer w.Close(ctx)
	if _, e = w.Exec(ctx, "DELETE FROM telemetry.polls WHERE false"); e == nil {
		t.Fatal("writer may delete observations")
	}
}
func same(a, b *int64) bool {
	if a == nil || b == nil {
		return a == b
	}
	return *a == *b
}
