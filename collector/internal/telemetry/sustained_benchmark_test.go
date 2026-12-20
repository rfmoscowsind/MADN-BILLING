package telemetry

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/jackc/pgx/v5"
)

// Opt-in synthetic QA, never part of the default test/skip count. Run only in
// the authorized isolated LXC with dedicated restricted writer/admin DSNs:
//
//	MADN_TELEMETRY_SUSTAINED_QA=1 go test -run '^$' \
//	  -bench '^BenchmarkSyntheticCollectorPeriodic$' -benchtime=1x -count=1 \
//	  -timeout=3m ./internal/telemetry
//
// This finite normalized-fixture rehearsal is not a device or capacity test.
func BenchmarkSyntheticCollectorPeriodic(b *testing.B) {
	b.StopTimer()
	if os.Getenv("MADN_TELEMETRY_SUSTAINED_QA") != "1" || b.N != 1 {
		b.Fatal("requires explicit sustained QA opt-in and -benchtime=1x")
	}
	dsn, adminDSN := os.Getenv("MADN_TELEMETRY_TEST_DSN"), os.Getenv("MADN_TELEMETRY_TEST_ADMIN_DSN")
	if dsn == "" || adminDSN == "" {
		b.Fatal("isolated telemetry writer/admin DSNs required")
	}
	require := func(err error) {
		b.Helper()
		if err != nil {
			b.Fatal(err)
		}
	}
	adminConfig, err := pgx.ParseConfig(adminDSN)
	if err != nil {
		b.Fatal("invalid synthetic admin DSN")
	}
	writerConfig, err := pgx.ParseConfig(dsn)
	if err != nil {
		b.Fatal("invalid synthetic writer DSN")
	}
	if adminConfig.Database != "madn_telemetry_test" || writerConfig.Database != "madn_telemetry_test" ||
		!strings.HasPrefix(adminConfig.Host, "/") || !strings.HasPrefix(writerConfig.Host, "/") ||
		adminConfig.Host != writerConfig.Host || adminConfig.Port != writerConfig.Port || adminConfig.User == writerConfig.User {
		b.Fatal("requires one socket-only test database and distinct restricted writer/admin roles")
	}
	for _, cfg := range []*pgx.ConnConfig{adminConfig, writerConfig} {
		for _, fallback := range cfg.Fallbacks {
			if fallback.Host != cfg.Host || fallback.Port != cfg.Port || !strings.HasPrefix(fallback.Host, "/") {
				b.Fatal("synthetic benchmark refuses remote or alternate database fallbacks")
			}
		}
	}
	setting := func(name string, fallback, minimum, maximum int) int {
		b.Helper()
		if os.Getenv(name) == "" {
			return fallback
		}
		value, err := strconv.Atoi(os.Getenv(name))
		if err != nil || value < minimum || value > maximum {
			b.Fatalf("%s must be between %d and %d", name, minimum, maximum)
		}
		return value
	}
	polls := setting("MADN_TELEMETRY_QA_POLLS", 31, 31, 181)
	sessions := setting("MADN_TELEMETRY_QA_SESSIONS", 1000, 1, 5000)
	ctx, cancel := context.WithTimeout(context.Background(), time.Duration(polls+120)*time.Second)
	defer cancel()
	admin, err := pgx.ConnectConfig(ctx, adminConfig)
	require(err)
	b.Cleanup(func() { _ = admin.Close(context.Background()) })
	var nas string
	require(admin.QueryRow(ctx, "SELECT gen_random_uuid()::text").Scan(&nas))
	stream := Stream{OrganizationID: 9190, NASID: nas, Source: "routeros"}
	args := []any{stream.OrganizationID, stream.NASID, stream.Source}
	where := " WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3"
	var existing int64
	require(admin.QueryRow(ctx, "SELECT count(*) FROM telemetry.polls"+where, args...).Scan(&existing))
	if existing != 0 {
		b.Fatal("synthetic benchmark stream must start empty")
	}
	b.Cleanup(func() {
		cleanup, stop := context.WithTimeout(context.Background(), 20*time.Second)
		defer stop()
		// A canceled aggregate can close its connection. Cleanup must acquire a
		// fresh bounded connection instead of depending on that failed session.
		connection, err := pgx.ConnectConfig(cleanup, adminConfig)
		if err != nil {
			b.Errorf("scoped synthetic cleanup connection failed: %v", err)
			return
		}
		defer connection.Close(cleanup)
		// Only this run's newly generated synthetic stream; never truncate tables.
		for _, table := range []string{"session_samples", "polls"} {
			if _, err := connection.Exec(cleanup, "DELETE FROM telemetry."+table+where, args...); err != nil {
				b.Errorf("scoped synthetic cleanup failed for %s: %v", table, err)
			}
		}
	})
	postgres, err := OpenPostgres(ctx, dsn)
	require(err)
	b.Cleanup(postgres.Close)
	var unsafeWriter bool
	require(postgres.pool.QueryRow(ctx, `SELECT
		has_table_privilege(current_user,'telemetry.polls','UPDATE,DELETE') OR
		has_table_privilege(current_user,'telemetry.session_samples','UPDATE,DELETE') OR
		has_schema_privilege(current_user,'telemetry','CREATE')`).Scan(&unsafeWriter))
	if unsafeWriter {
		b.Fatal("benchmark writer must not update/delete observations or create schema objects")
	}
	storage := "postgresql"
	var timescale bool
	require(admin.QueryRow(ctx, "SELECT EXISTS(SELECT 1 FROM pg_extension WHERE extname='timescaledb')").Scan(&timescale))
	if timescale {
		var hypertable bool
		require(admin.QueryRow(ctx, "SELECT EXISTS(SELECT 1 FROM timescaledb_information.hypertables WHERE hypertable_schema='telemetry' AND hypertable_name='session_samples')").Scan(&hypertable))
		if hypertable {
			storage = "timescaledb_session_samples"
		}
	}
	const interval = time.Second
	target := Target{Stream: stream, Fixture: "synthetic-periodic-fixture", FreshnessMS: 3000, MaxGapMS: 3000}
	config := Config{Targets: []Target{target}, Concurrency: 1, IntervalMS: 1000, PollTimeoutMS: 1000,
		DrainTimeoutMS: 10000, SpoolDir: filepath.Join(b.TempDir(), "spool"), SpoolMaxBytes: 8 * MaxSnapshotBytes, SpoolMaxFiles: 4}
	require(config.Validate())
	spool, err := OpenSpool(config.SpoolDir, config.SpoolMaxBytes, config.SpoolMaxFiles)
	require(err)
	b.Cleanup(func() { require(spool.Close()) })
	sink := &sustainedMeasuredSink{postgres: postgres, spool: spool}
	var snapshots []Snapshot
	var jitter, cycles []time.Duration
	var totals CycleResult
	var delayedPolls, cycleOverruns int
	var periodicElapsed time.Duration
	var replayPut, replayDuplicatePut, replayDrain []time.Duration
	var completedReplays int
	b.ResetTimer()
	b.StartTimer()
	start := time.Now()
	phase, phaseStarted := "periodic", start
	progress := func(event string) {
		files, used, pendingErr := spool.Pending()
		metrics := map[string]any{
			"event": event, "phase": phase, "elapsed_seconds": time.Since(start).Seconds(),
			"phase_elapsed_seconds": time.Since(phaseStarted).Seconds(), "periodic_elapsed_seconds": periodicElapsed.Seconds(),
			"planned_polls": polls, "fixture_sessions": sessions, "completed_cycles": len(cycles),
			"queued": totals.Queued, "persisted_cycles": totals.Replayed, "poll_errors": totals.PollErrors, "not_persisted": totals.NotPersisted,
			"completed_exact_replays": completedReplays, "cycle_overruns": cycleOverruns, "delayed_polls": delayedPolls,
			"ingest_ms": sustainedDurationStats(sink.ingest), "replay_ms": sustainedDurationStats(sink.replay),
			"failed_ingest_ms": sustainedDurationStats(sink.failedIngest), "failed_replay_ms": sustainedDurationStats(sink.failedReplay),
			"replay_put_ms": sustainedDurationStats(replayPut), "replay_duplicate_put_ms": sustainedDurationStats(replayDuplicatePut),
			"replay_drain_ms": sustainedDurationStats(replayDrain), "cycle_ms": sustainedDurationStats(cycles),
			"poll_lateness_ms": sustainedDurationStats(jitter), "spool_files": files, "spool_bytes": used,
			"spool_peak_files": sink.peakFiles, "spool_peak_bytes": sink.peakBytes,
			"pending_read_failed": pendingErr != nil, "context_expired": ctx.Err() != nil,
		}
		encoded, err := json.Marshal(metrics)
		if err == nil {
			// Bounded progress survives a fatal assertion; it is diagnostic evidence,
			// never a replacement for the unchanged final correctness assertions.
			fmt.Printf("MADN_SUSTAINED_QA_PROGRESS %s\n", encoded)
		}
	}
	defer func() {
		if phase != "complete" {
			progress("partial_failure")
		}
	}()
	startedAt := start.UTC().Truncate(time.Microsecond).Add(-time.Minute)
	for index := 0; index < polls; index++ {
		due := start.Add(time.Duration(index) * interval)
		if delay := time.Until(due); delay > 0 {
			timer := time.NewTimer(delay)
			select {
			case <-timer.C:
			case <-ctx.Done():
				timer.Stop()
				b.Fatal("bounded synthetic benchmark deadline exceeded")
			}
		}
		adapter := &sustainedSyntheticAdapter{index: index, sessions: sessions, due: due, startedAt: startedAt}
		// Refuse destination ingest for three cycles while source polling continues.
		// This exercises queue recovery, not a claim of an actual database outage.
		sink.unavailable = index >= 10 && index < 13
		cycleStart := time.Now()
		result, err := RunCycle(ctx, config, adapter, spool, sink)
		elapsed := time.Since(cycleStart)
		if sink.unavailable {
			if !errors.Is(err, errSustainedSyntheticUnavailable) {
				b.Fatalf("synthetic refusal not surfaced: %v", err)
			}
		} else {
			require(err)
		}
		totals.Queued += result.Queued
		totals.Replayed += result.Replayed
		totals.PollErrors += result.PollErrors
		totals.NotPersisted += result.NotPersisted
		cycles = append(cycles, elapsed)
		jitter = append(jitter, adapter.jitter)
		if adapter.jitter >= interval {
			delayedPolls++
		}
		if elapsed >= interval {
			cycleOverruns++
		}
		snapshots = append(snapshots, Snapshot{Stream: stream, Observation: adapter.observation, FreshnessMS: target.FreshnessMS, MaxGapMS: target.MaxGapMS})
		files, used, err := spool.Pending()
		require(err)
		if files > config.SpoolMaxFiles || used > config.SpoolMaxBytes {
			b.Fatal("spool exceeded configured bounds")
		}
		if (index+1)%30 == 0 {
			progress("periodic_progress")
		}
	}
	periodicElapsed = time.Since(start)
	if periodicElapsed < time.Duration(polls-1)*interval || totals.Queued != polls || totals.Replayed != polls || totals.PollErrors != 0 || totals.NotPersisted != 0 {
		b.Fatalf("incomplete periodic run: elapsed=%s result=%+v", periodicElapsed, totals)
	}
	progress("periodic_complete")
	phase, phaseStarted = "replay", time.Now()
	sink.replaying = true
	for _, snapshot := range snapshots {
		// Duplicate local puts must coalesce; replay after a committed write must
		// retain the original samples rather than adding another copy.
		putStarted := time.Now()
		err := spool.Put(snapshot)
		replayPut = append(replayPut, time.Since(putStarted))
		require(err)
		putStarted = time.Now()
		err = spool.Put(snapshot)
		replayDuplicatePut = append(replayDuplicatePut, time.Since(putStarted))
		require(err)
		files, _, err := spool.Pending()
		require(err)
		if files != 1 {
			b.Fatal("duplicate local snapshot did not coalesce")
		}
		drainStarted := time.Now()
		count, err := spool.Drain(ctx, sink, 1)
		replayDrain = append(replayDrain, time.Since(drainStarted))
		require(err)
		if count != 1 {
			b.Fatal("exact committed snapshot replay did not drain once")
		}
		completedReplays++
		if completedReplays%30 == 0 {
			progress("replay_progress")
		}
	}
	progress("replay_complete")
	phase, phaseStarted = "verification", time.Now()
	b.StopTimer()
	files, used, err := spool.Pending()
	require(err)
	if files != 0 || used != 0 || sink.peakFiles > config.SpoolMaxFiles || sink.peakBytes > config.SpoolMaxBytes {
		b.Fatal("bounded backlog was not fully recovered")
	}
	var actualPolls, completePolls, actualSamples int64
	require(admin.QueryRow(ctx, "SELECT count(*),count(*) FILTER (WHERE state='complete') FROM telemetry.polls"+where, args...).Scan(&actualPolls, &completePolls))
	require(admin.QueryRow(ctx, "SELECT count(*) FROM telemetry.session_samples"+where, args...).Scan(&actualSamples))
	if actualPolls != int64(polls) || completePolls != int64(polls) || actualSamples != int64(polls*sessions) {
		b.Fatalf("missing or duplicate evidence: polls=%d complete=%d samples=%d", actualPolls, completePolls, actualSamples)
	}
	// This is a newly bulk-populated QA database. Refresh its planning statistics
	// for the separate diagnostic aggregate; periodic ingest timings above are
	// measured before this maintenance. Do not present the aggregate as a cold
	// planner benchmark or silently rely on a later autovacuum/analyze cycle.
	_, err = admin.Exec(ctx, "ANALYZE telemetry.polls")
	require(err)
	_, err = admin.Exec(ctx, "ANALYZE telemetry.session_samples")
	require(err)
	phase, phaseStarted = "quality", time.Now()
	qualityStart := time.Now()
	quality := map[string]int64{}
	rows, err := admin.Query(ctx, "SELECT quality,count(*) FROM telemetry.session_intervals"+where+" GROUP BY quality", args...)
	require(err)
	defer rows.Close()
	for rows.Next() {
		var name string
		var count int64
		require(rows.Scan(&name, &count))
		quality[name] = count
	}
	require(rows.Err())
	rows.Close()
	qualityElapsed := time.Since(qualityStart)
	if len(sink.ingest) != polls || len(sink.replay) != polls || sink.peakFiles < 3 {
		b.Fatal("periodic ingest, exact replay, or three-cycle backlog was not exercised")
	}
	metrics := map[string]any{
		"storage": storage, "fixture_sessions": sessions, "interval_ms": interval.Milliseconds(), "planned_polls": polls,
		"elapsed_seconds": periodicElapsed.Seconds(), "polls": actualPolls, "samples": actualSamples,
		"missing_polls": int64(polls) - actualPolls, "missing_samples": int64(polls*sessions) - actualSamples,
		"exact_replays": len(sink.replay), "poll_errors": totals.PollErrors, "not_persisted": totals.NotPersisted,
		"synthetic_ingest_refusals": sink.refusals, "refusal_cycles": 3, "delayed_polls": delayedPolls, "cycle_overruns": cycleOverruns,
		"spool_peak_files": sink.peakFiles, "spool_peak_bytes": sink.peakBytes, "spool_max_files": config.SpoolMaxFiles,
		"spool_max_bytes": config.SpoolMaxBytes, "spool_final_files": files, "spool_final_bytes": used,
		"ingest_ms": sustainedPercentiles(sink.ingest), "replay_ms": sustainedPercentiles(sink.replay),
		"replay_put_ms": sustainedDurationStats(replayPut), "replay_duplicate_put_ms": sustainedDurationStats(replayDuplicatePut),
		"replay_drain_ms":  sustainedDurationStats(replayDrain),
		"poll_lateness_ms": sustainedPercentiles(jitter), "cycle_ms": sustainedPercentiles(cycles), "interval_quality": quality,
		"statistics_refreshed_after_ingest": true, "quality_query_ms": float64(qualityElapsed) / float64(time.Millisecond),
		"pool_wait_count": postgres.pool.Stat().EmptyAcquireCount(), "pool_acquire_duration_ms": postgres.pool.Stat().AcquireDuration().Milliseconds(),
		"pool_max_connections": postgres.pool.Stat().MaxConns(),
	}
	encoded, err := json.Marshal(metrics)
	require(err)
	b.Logf("MADN_SUSTAINED_QA %s", encoded)
	for label, durations := range map[string][]time.Duration{"ingest": sink.ingest, "replay": sink.replay, "poll-lateness": jitter, "cycle": cycles} {
		for percentile, value := range sustainedPercentiles(durations) {
			b.ReportMetric(value, label+"-"+percentile+"-ms")
		}
	}
	b.ReportMetric(float64(actualSamples), "samples")
	b.ReportMetric(float64(sink.peakFiles), "spool-peak-files")
	b.ReportMetric(float64(delayedPolls), "delayed-polls")
	phase = "complete"
}

var errSustainedSyntheticUnavailable = errors.New("synthetic destination temporarily unavailable")

type sustainedSyntheticAdapter struct {
	index, sessions int
	due, startedAt  time.Time
	observation     Observation
	jitter          time.Duration
}

func (a *sustainedSyntheticAdapter) Poll(ctx context.Context, _ Target) (Observation, error) {
	if err := ctx.Err(); err != nil {
		return Observation{}, err
	}
	a.jitter = time.Since(a.due)
	if a.jitter < 0 {
		a.jitter = 0
	}
	a.observation = Observation{ObservedAt: time.Now().UTC().Truncate(time.Microsecond), State: "complete", Sessions: make([]Session, 0, a.sessions)}
	for index := 0; index < a.sessions; index++ {
		a.observation.Sessions = append(a.observation.Sessions, Session{
			SessionKey: fmt.Sprintf("qa-periodic-session-%04d", index), SubscriberKey: fmt.Sprintf("qa-periodic-subscriber-%04d", index),
			UptimeSeconds: ptr(int64(60 + a.index)), DownloadBytes: ptr(int64(100000 + a.index*1000)),
			UploadBytes: ptr(int64(10000 + a.index*128)), StartedAt: &a.startedAt,
		})
	}
	return a.observation, nil
}

type sustainedMeasuredSink struct {
	postgres                   *Postgres
	spool                      *Spool
	unavailable, replaying     bool
	ingest, replay             []time.Duration
	failedIngest, failedReplay []time.Duration
	peakFiles, refusals        int
	peakBytes                  int64
}

func (s *sustainedMeasuredSink) Ingest(ctx context.Context, snapshot Snapshot) error {
	// This wrapper is used only by Drain, which already holds spool.mu. Calling
	// Pending here would deadlock; the internal read is safe under that lock.
	names, used, err := s.spool.entries()
	if err != nil {
		return err
	}
	if len(names) > s.peakFiles {
		s.peakFiles = len(names)
	}
	if used > s.peakBytes {
		s.peakBytes = used
	}
	if s.unavailable {
		s.refusals++
		return errSustainedSyntheticUnavailable
	}
	start := time.Now()
	if err := s.postgres.Ingest(ctx, snapshot); err != nil {
		if s.replaying {
			s.failedReplay = append(s.failedReplay, time.Since(start))
		} else {
			s.failedIngest = append(s.failedIngest, time.Since(start))
		}
		return err
	}
	if s.replaying {
		s.replay = append(s.replay, time.Since(start))
	} else {
		s.ingest = append(s.ingest, time.Since(start))
	}
	return nil
}

func sustainedDurationStats(values []time.Duration) map[string]float64 {
	result := sustainedPercentiles(values)
	var total, maximum time.Duration
	for _, value := range values {
		total += value
		if value > maximum {
			maximum = value
		}
	}
	result["count"] = float64(len(values))
	result["total"] = float64(total) / float64(time.Millisecond)
	result["max"] = float64(maximum) / float64(time.Millisecond)
	return result
}

func sustainedPercentiles(values []time.Duration) map[string]float64 {
	ordered := append([]time.Duration{}, values...)
	sort.Slice(ordered, func(i, j int) bool { return ordered[i] < ordered[j] })
	result := map[string]float64{}
	for name, percentile := range map[string]int{"p50": 50, "p95": 95, "p99": 99} {
		// Nearest-rank percentiles over this run's bounded observation count.
		index := (len(ordered)*percentile+99)/100 - 1
		if index >= 0 {
			result[name] = float64(ordered[index]) / float64(time.Millisecond)
		}
	}
	return result
}
