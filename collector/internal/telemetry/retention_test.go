package telemetry

import (
	"context"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/jackc/pgx/v5"
)

func TestRetentionPresetAndScope(t *testing.T) {
	day := time.Now().UTC().Truncate(24*time.Hour).AddDate(0, 0, -40)
	c := RetentionConfig{Stream: Stream{910, "91000000-0000-4000-8000-000000000001", "routeros"}, Preset: "standard", PolicyVersion: 1, StorageBudgetBytes: 1 << 30}
	check(t, c.Validate(day))
	if RetentionPresets["standard"] != (RetentionPreset{30, 90, 12, 2}) || RetentionPresets["hemat"] != (RetentionPreset{7, 30, 6, 1}) || RetentionPresets["extended"] != (RetentionPreset{90, 180, 24, 5}) {
		t.Fatal("approved retention presets changed")
	}
	for _, bad := range []RetentionConfig{
		{Stream: c.Stream, Preset: "unbounded", PolicyVersion: 1, StorageBudgetBytes: 1 << 30},
		{Stream: c.Stream, Preset: "standard", PolicyVersion: 0, StorageBudgetBytes: 1 << 30},
		{Stream: c.Stream, Preset: "standard", PolicyVersion: 1, StorageBudgetBytes: 0},
		{Stream: c.Stream, Preset: "standard", PolicyVersion: 1, StorageBudgetBytes: 1 << 30, Purge: true},
	} {
		if bad.Validate(day) == nil {
			t.Fatal("invalid retention setting accepted")
		}
	}
	if c.Validate(day.Add(time.Second)) == nil || c.Validate(time.Now().UTC().Truncate(24*time.Hour)) == nil {
		t.Fatal("unfinished/partial UTC day accepted")
	}
}

func TestRetentionCalendarExpiry(t *testing.T) {
	for _, tc := range []struct {
		now           string
		months, years int
		want          string
	}{
		{"2026-08-31", 6, 0, "2026-02-28"},
		{"2024-08-31", 6, 0, "2024-02-29"},
		{"2024-02-29", 12, 0, "2023-02-28"},
		{"2024-02-29", 0, 1, "2023-02-28"},
		{"2026-12-20", 24, 0, "2024-12-20"},
		{"2026-12-20", 0, 5, "2021-12-20"},
	} {
		now, err := time.Parse(time.DateOnly, tc.now)
		check(t, err)
		if got := retentionCalendarCutoff(now, tc.months, tc.years).Format(time.DateOnly); got != tc.want {
			t.Fatalf("calendar retention %s: got %s want %s", tc.now, got, tc.want)
		}
	}
}

func retentionTestDatabase(t *testing.T, ctx context.Context, admin *pgx.Conn, dsn, name string) string {
	t.Helper()
	if name != "madn_telemetry_restore_test" && name != "madn_telemetry_v1_test" {
		t.Fatal("invalid private QA database")
	}
	var exists bool
	check(t, admin.QueryRow(ctx, "SELECT EXISTS(SELECT 1 FROM pg_database WHERE datname=$1)", name).Scan(&exists))
	if exists {
		t.Fatal("private test destination already exists; inspect before retry")
	}
	_, e := admin.Exec(ctx, "CREATE DATABASE "+pgx.Identifier{name}.Sanitize())
	check(t, e)
	t.Cleanup(func() {
		cleanup, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		c, e := pgx.Connect(cleanup, dsn)
		if e != nil {
			t.Error("cleanup connection failed")
			return
		}
		defer c.Close(cleanup)
		if _, e = c.Exec(cleanup, "DROP DATABASE "+pgx.Identifier{name}.Sanitize()); e != nil {
			t.Error("private QA database cleanup failed")
		}
	})
	cfg, e := pgx.ParseConfig(dsn)
	check(t, e)
	cfg.Database = name
	// pgx ConnString reflects the original DSN; reconstruct via safe URL escaping.
	return "host=" + cfg.Host + " port=" + strconv.Itoa(int(cfg.Port)) + " dbname=" + name + " user=" + cfg.User + " sslmode=disable"
}

func TestRetainedV1UpgradeIntegration(t *testing.T) {
	dsn := os.Getenv("MADN_TELEMETRY_TEST_ADMIN_DSN")
	if dsn == "" {
		t.Skip("isolated telemetry DB not configured")
	}
	cfg, e := pgx.ParseConfig(dsn)
	check(t, e)
	if cfg.Database != "madn_telemetry_test" || !strings.HasPrefix(cfg.Host, "/") {
		t.Fatal("isolated local telemetry database required")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 60*time.Second)
	defer cancel()
	admin, e := pgx.Connect(ctx, dsn)
	check(t, e)
	defer admin.Close(ctx)
	v1DSN := retentionTestDatabase(t, ctx, admin, dsn, "madn_telemetry_v1_test")
	conn, e := pgx.Connect(ctx, v1DSN)
	check(t, e)
	defer conn.Close(ctx)
	before, e := os.ReadFile("../../testdata/schema_v1.sql")
	check(t, e)
	_, e = conn.Exec(ctx, string(before))
	check(t, e)
	_, e = conn.Exec(ctx, `INSERT INTO telemetry.polls(observed_at,organization_id,nas_id,source,state,reason,freshness_ms,max_gap_ms,payload_sha256,session_count)
	 SELECT t,1,'91000000-0000-4000-8000-000000000001',s,'complete','',60000,90000,repeat('a',64),1
	 FROM unnest(ARRAY[timestamptz '2026-01-01 00:00:00+00',timestamptz '2026-01-01 00:00:30+00']) t CROSS JOIN unnest(ARRAY['routeros','radius']) s;
	 INSERT INTO telemetry.session_samples(observed_at,organization_id,nas_id,source,session_key,subscriber_key,uptime_seconds,download_bytes,upload_bytes)
	 SELECT observed_at,organization_id,nas_id,source,'session','subscriber',60+extract(second from observed_at)::bigint,1000+extract(second from observed_at)::bigint*10,200 FROM telemetry.polls`)
	check(t, e)
	upgrade, e := os.ReadFile("../../../infra/telemetry/001a_upgrade_retained_v1.sql")
	check(t, e)
	_, e = conn.Exec(ctx, string(upgrade))
	check(t, e)
	var version, rows int
	check(t, conn.QueryRow(ctx, "SELECT version FROM telemetry.schema_version").Scan(&version))
	if version != 2 {
		t.Fatal(version)
	}
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM telemetry.session_samples WHERE sampled_at IS NULL AND started_at IS NULL").Scan(&rows))
	if rows != 4 {
		t.Fatal("retained rows or timestamp provenance changed")
	}
	var quality string
	var delta *int64
	check(t, conn.QueryRow(ctx, "SELECT quality,download_delta_bytes FROM telemetry.session_intervals WHERE source='routeros' ORDER BY observed_at DESC LIMIT 1").Scan(&quality, &delta))
	if quality != "ok" || delta == nil || *delta != 300 {
		t.Fatal("router retained delta incorrect")
	}
	check(t, conn.QueryRow(ctx, "SELECT quality,download_delta_bytes FROM telemetry.session_intervals WHERE source='radius' ORDER BY observed_at DESC LIMIT 1").Scan(&quality, &delta))
	if quality != "unknown" || delta != nil {
		t.Fatal("missing historical RADIUS timestamp fabricated")
	}
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM telemetry.polls WHERE payload_sha256=repeat('a',64)").Scan(&rows))
	if rows != 4 {
		t.Fatal("retained digests changed")
	}
	if _, e = conn.Exec(ctx, string(upgrade)); e == nil {
		t.Fatal("wrong version migration accepted")
	}
	_, _ = conn.Exec(ctx, "ROLLBACK")
}

func TestRetentionActualRestoreAndExpiryIntegration(t *testing.T) {
	dsn := os.Getenv("MADN_TELEMETRY_TEST_ADMIN_DSN")
	writerDSN := os.Getenv("MADN_TELEMETRY_TEST_DSN")
	if dsn == "" || writerDSN == "" {
		t.Skip("isolated telemetry DB not configured")
	}
	cfg, e := pgx.ParseConfig(dsn)
	check(t, e)
	if cfg.Database != "madn_telemetry_test" || !strings.HasPrefix(cfg.Host, "/") {
		t.Fatal("isolated local telemetry database required")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 180*time.Second)
	defer cancel()
	conn, e := pgx.Connect(ctx, dsn)
	check(t, e)
	defer conn.Close(ctx)
	day := time.Now().UTC().Truncate(24*time.Hour).AddDate(0, 0, -40)
	c := RetentionConfig{Stream: Stream{910, "91000000-0000-4000-8000-000000000001", "routeros"}, Preset: "standard", PolicyVersion: 1, StorageBudgetBytes: 4 << 30}
	defer func() {
		cleanup, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		for _, table := range []string{"traffic_rollups", "retention_windows", "session_samples", "polls"} {
			_, e := conn.Exec(cleanup, "DELETE FROM telemetry."+table+" WHERE organization_id=910")
			if e != nil {
				t.Error("retention fixture cleanup failed")
			}
		}
	}()
	p, e := OpenPostgres(ctx, writerDSN)
	check(t, e)
	defer p.Close()
	base := Snapshot{Stream: c.Stream, Observation: Observation{ObservedAt: day.Add(30 * time.Second), State: "complete", Sessions: []Session{{SessionKey: strings.Repeat("b", 64), SubscriberKey: strings.Repeat("c", 64), UptimeSeconds: ptr(60), DownloadBytes: ptr(1000), UploadBytes: ptr(200)}}}, FreshnessMS: 60000, MaxGapMS: 90000}
	check(t, p.Ingest(ctx, base))
	b := base
	b.ObservedAt = day.Add(time.Minute)
	b.Sessions = append([]Session{}, base.Sessions...)
	b.Sessions[0].UptimeSeconds = ptr(90)
	b.Sessions[0].DownloadBytes = ptr(1100)
	b.Sessions[0].UploadBytes = ptr(210)
	stamp := b.ObservedAt
	b.Sessions[0].SampledAt = &stamp
	check(t, p.Ingest(ctx, b))
	repeat := b
	repeat.ObservedAt = day.Add(90 * time.Second)
	check(t, p.Ingest(ctx, repeat))
	reset := base
	reset.ObservedAt = day.Add(2 * time.Minute)
	check(t, p.Ingest(ctx, reset))
	failed := base
	failed.ObservedAt = day.Add(150 * time.Second)
	failed.State = "error"
	failed.Reason = "timeout"
	failed.Sessions = nil
	check(t, p.Ingest(ctx, failed))
	gap := base
	gap.ObservedAt = day.Add(3 * time.Minute)
	check(t, p.Ingest(ctx, gap))
	unknown := base
	unknown.ObservedAt = day.Add(210 * time.Second)
	unknown.Sessions = append([]Session{}, base.Sessions...)
	unknown.Sessions[0].DownloadBytes = nil
	check(t, p.Ingest(ctx, unknown))
	out, e := MaintainRetentionDay(ctx, dsn, "", c, day)
	check(t, e)
	if out.Samples != 6 || out.Polls != 7 || out.Rollups < 3 {
		t.Fatalf("bad coverage %+v", out)
	}
	var samples, valid, repeated, first, gaps, resets, unknowns int
	var down *string
	check(t, conn.QueryRow(ctx, `SELECT samples,valid_intervals,repeated,first,gap,reset,unknown,download_bytes::text FROM telemetry.traffic_rollups WHERE organization_id=910 AND resolution_seconds=86400`).Scan(&samples, &valid, &repeated, &first, &gaps, &resets, &unknowns, &down))
	if samples != 6 || valid != 1 || repeated != 1 || first != 1 || gaps != 1 || resets != 1 || unknowns != 1 || down == nil || *down != "100" {
		t.Fatalf("quality or totals changed: %d %d %d %d %d %d %d %v", samples, valid, repeated, first, gaps, resets, unknowns, down)
	}
	q, e := OpenNOC(ctx, dsn)
	check(t, e)
	defer q.Close()
	scope := NOCScope{c.OrganizationID, c.NASID, c.Source}
	buckets, e := q.TrafficRollups(ctx, scope, strings.Repeat("c", 64), day, day, day.Add(time.Hour), 3600)
	check(t, e)
	if len(buckets) != 1 || buckets[0].DownloadBytes == nil || *buckets[0].DownloadBytes != "100" || buckets[0].Samples != 6 {
		t.Fatal("retained reader totals or quality changed")
	}
	boundary, e := q.TrafficRollups(ctx, scope, strings.Repeat("c", 64), day.Add(time.Minute), day.Add(time.Minute), day.Add(2*time.Minute), 60)
	check(t, e)
	if len(boundary) != 1 || boundary[0].BoundaryExcluded != 1 || boundary[0].DownloadBytes != nil {
		t.Fatal("prior ownership crossed aggregate boundary")
	}
	other, e := q.TrafficRollups(ctx, NOCScope{911, c.NASID, c.Source}, strings.Repeat("c", 64), day, day, day.Add(time.Hour), 3600)
	check(t, e)
	if len(other) != 0 {
		t.Fatal("aggregate organization scope violated")
	}
	again, e := MaintainRetentionDay(ctx, dsn, "", c, day)
	check(t, e)
	if again.Rollups != out.Rollups {
		t.Fatal("refresh duplicated rollups")
	}
	bad := c
	bad.StorageBudgetBytes = 1
	if _, e = MaintainRetentionDay(ctx, dsn, "", bad, day); e == nil {
		t.Fatal("capacity gate skipped")
	}
	nextDay := base
	nextDay.ObservedAt = day.Add(24*time.Hour + 30*time.Second)
	check(t, p.Ingest(ctx, nextDay))
	restoreDSN := retentionTestDatabase(t, ctx, conn, dsn, "madn_telemetry_restore_test")
	archive := filepath.Join(t.TempDir(), "telemetry.dump")
	f, e := os.OpenFile(archive, os.O_CREATE|os.O_WRONLY, 0600)
	check(t, e)
	check(t, f.Close())
	if output, e := exec.CommandContext(ctx, "pg_dump", "--format=custom", "--file="+archive, dsn).CombinedOutput(); e != nil {
		t.Fatalf("synthetic backup failed: %s", output)
	}
	r, e := pgx.Connect(ctx, restoreDSN)
	check(t, e)
	var timescale bool
	check(t, conn.QueryRow(ctx, "SELECT EXISTS(SELECT 1 FROM pg_extension WHERE extname='timescaledb')").Scan(&timescale))
	if timescale {
		_, e = r.Exec(ctx, "CREATE EXTENSION timescaledb; SELECT timescaledb_pre_restore()")
		check(t, e)
	}
	if output, e := exec.CommandContext(ctx, "pg_restore", "--no-owner", "--no-privileges", "--single-transaction", "--dbname="+restoreDSN, archive).CombinedOutput(); e != nil {
		_ = r.Close(ctx)
		t.Fatalf("synthetic actual restore failed: %s", output)
	}
	if timescale {
		_, e = r.Exec(ctx, "SELECT timescaledb_post_restore()")
		check(t, e)
	}
	check(t, r.Close(ctx))
	c.Purge = true
	c.BackupFile = archive
	c.Preset = "hemat"
	c.PolicyVersion = 2
	var historyBefore, historyAfter int64
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM telemetry.closed_session_evidence").Scan(&historyBefore))
	result, e := MaintainRetentionDay(ctx, dsn, restoreDSN, c, day)
	check(t, e)
	if !result.BackupRestored || result.PurgedSamples != 5 || result.PurgedPolls != 6 {
		t.Fatalf("actual restore/purge mismatch: %+v", result)
	}
	var retained int
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM telemetry.traffic_rollups WHERE organization_id=910").Scan(&retained))
	if retained != 2 {
		t.Fatal("hour/day rollups should remain after minute expiry")
	}
	if e = p.Ingest(ctx, base); e == nil {
		t.Fatal("expired raw window reopened")
	}
	if _, e = MaintainRetentionDay(ctx, dsn, "", RetentionConfig{Stream: c.Stream, Preset: c.Preset, PolicyVersion: 1, StorageBudgetBytes: c.StorageBudgetBytes}, day); e == nil {
		t.Fatal("purged raw refreshed from incomplete data")
	}
	nextResult, e := MaintainRetentionDay(ctx, dsn, restoreDSN, c, day.Add(24*time.Hour))
	check(t, e)
	if !nextResult.BackupRestored || nextResult.PurgedSamples != 1 || nextResult.PurgedPolls != 1 {
		t.Fatalf("sealed predecessor cleanup failed: %+v", nextResult)
	}
	var boundaries int
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM telemetry.polls WHERE organization_id=910").Scan(&boundaries))
	if boundaries != 1 {
		t.Fatal("obsolete raw boundaries accumulated")
	}
	// Independent session closure evidence is outside the purge scope.
	check(t, conn.QueryRow(ctx, "SELECT count(*) FROM telemetry.closed_session_evidence").Scan(&historyAfter))
	if historyBefore != historyAfter {
		t.Fatal("closed history changed")
	}
}

func TestRetentionBoundedLoadIntegration(t *testing.T) {
	dsn, writerDSN, readerDSN := os.Getenv("MADN_TELEMETRY_TEST_ADMIN_DSN"), os.Getenv("MADN_TELEMETRY_TEST_DSN"), os.Getenv("MADN_NOC_TEST_READER_DSN")
	if dsn == "" || writerDSN == "" || readerDSN == "" {
		t.Skip("isolated telemetry writer/admin/reader not configured")
	}
	cfg, e := pgx.ParseConfig(dsn)
	check(t, e)
	if cfg.Database != "madn_telemetry_test" || !strings.HasPrefix(cfg.Host, "/") {
		t.Fatal("isolated local telemetry database required")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 180*time.Second)
	defer cancel()
	conn, e := pgx.Connect(ctx, dsn)
	check(t, e)
	defer conn.Close(ctx)
	defer func() {
		cleanup, cancel := context.WithTimeout(context.Background(), 15*time.Second)
		defer cancel()
		for _, table := range []string{"traffic_rollups", "retention_windows", "session_samples", "polls"} {
			_, e := conn.Exec(cleanup, "DELETE FROM telemetry."+table+" WHERE organization_id=918")
			if e != nil {
				t.Error("bounded retention load cleanup failed")
			}
		}
	}()
	writer, e := OpenPostgres(ctx, writerDSN)
	check(t, e)
	defer writer.Close()
	day := time.Now().UTC().Truncate(24*time.Hour).AddDate(0, 0, -2)
	c := RetentionConfig{Stream: Stream{918, "91800000-0000-4000-8000-000000000001", "routeros"}, Preset: "standard", PolicyVersion: 1, StorageBudgetBytes: 4 << 30}
	started := time.Now()
	const subscribers, polls = 1000, 61
	for poll := 0; poll < polls; poll++ {
		observation := day.Add(time.Duration(poll*30+15) * time.Second)
		snapshot := Snapshot{Stream: c.Stream, Observation: Observation{ObservedAt: observation, State: "complete", Sessions: make([]Session, subscribers)}, FreshnessMS: 60000, MaxGapMS: 90000}
		for i := 0; i < subscribers; i++ {
			snapshot.Sessions[i] = Session{SessionKey: fmt.Sprintf("%064x", i+1), SubscriberKey: fmt.Sprintf("%064x", i+10001),
				UptimeSeconds: ptr(int64(60 + poll*30)), DownloadBytes: ptr(int64(10000 + poll*1000)), UploadBytes: ptr(int64(2000 + poll*100))}
		}
		check(t, writer.Ingest(ctx, snapshot))
	}
	ingested := time.Since(started)
	aggregateStart := time.Now()
	result, e := MaintainRetentionDay(ctx, dsn, "", c, day)
	check(t, e)
	aggregated := time.Since(aggregateStart)
	if result.Samples != subscribers*polls || result.Polls != polls {
		t.Fatalf("bounded load coverage mismatch: %+v", result)
	}
	reader, e := OpenNOC(ctx, readerDSN)
	check(t, e)
	defer reader.Close()
	queryStart := time.Now()
	rows, e := reader.TrafficRollups(ctx, NOCScope{c.OrganizationID, c.NASID, c.Source}, fmt.Sprintf("%064x", 10001), day, day, day.Add(time.Hour), 3600)
	check(t, e)
	queryTime := time.Since(queryStart)
	if len(rows) != 1 || rows[0].DownloadBytes == nil || *rows[0].DownloadBytes != "60000" || rows[0].ValidIntervals != 60 {
		t.Fatal("bounded load exact retained totals changed")
	}
	var currentBytes int64
	check(t, conn.QueryRow(ctx, "SELECT pg_database_size(current_database())").Scan(&currentBytes))
	if currentBytes > c.StorageBudgetBytes {
		t.Fatal("bounded load exceeded approved private QA budget")
	}
	t.Logf("bounded load: subscribers=%d polls=%d samples=%d rollups=%d ingestion=%s aggregate=%s scoped_read=%s database_bytes=%d", subscribers, polls, result.Samples, result.Rollups, ingested, aggregated, queryTime, currentBytes)
}
