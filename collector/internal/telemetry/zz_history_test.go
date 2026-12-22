package telemetry

import (
	"context"
	"encoding/base64"
	"errors"
	"os"
	"testing"
	"time"

	"github.com/jackc/pgx/v5"
)

func TestClosedHistoryWindowAndDigest(t *testing.T) {
	now := normalizedTime(time.Now())
	q := HistoryRequest{Stream: example(now).Stream, RunID: "00000000-0000-4000-8000-000000000101", From: now.Add(-time.Hour), Until: now}
	q.Source = "radius"
	check(t, q.validate(now))
	bad := q
	bad.Until = now.Add(time.Second)
	if bad.validate(now) == nil {
		t.Fatal("future window accepted")
	}
	bad = q
	bad.From = now.Add(-8 * 24 * time.Hour)
	if bad.validate(now) == nil {
		t.Fatal("unbounded window accepted")
	}
	bad = q
	bad.Source = "routeros"
	if bad.validate(now) == nil {
		t.Fatal("non-RADIUS history accepted")
	}
	bad = q
	bad.From = bad.From.Add(time.Nanosecond)
	if bad.validate(now) == nil {
		t.Fatal("submicrosecond cursor accepted")
	}
	e := ClosedEvidence{RecordKey: opaque(qaKey(), q.Stream, "record", "r"), SessionKey: opaque(qaKey(), q.Stream, "session", "s"), SubscriberKey: opaque(qaKey(), q.Stream, "subscriber", "u"), StartedAt: q.From, StoppedAt: q.Until, DurationSeconds: ptr(3600), DownloadBytes: ptr(200), UploadBytes: ptr(100), Cause: "nas-reboot"}
	h, err := evidenceDigest(e)
	check(t, err)
	e.StartedAt = e.StartedAt.In(time.FixedZone("qa", 7*3600))
	h2, err := evidenceDigest(e)
	check(t, err)
	if h != h2 {
		t.Fatal("timezone changes evidence identity")
	}
	e.DownloadBytes = ptr(201)
	h2, err = evidenceDigest(e)
	check(t, err)
	if h2 == h {
		t.Fatal("counter correction not detected")
	}
	e.UploadBytes = ptr(-1)
	if _, err = evidenceDigest(e); err == nil {
		t.Fatal("negative counter accepted")
	}
	raw := "NAS reboot"
	if causeLabel(&raw) != "nas-reboot" {
		t.Fatal("vendor cause mapping")
	}
	raw = "private unexpected text"
	if causeLabel(&raw) != "other" || causeLabel(nil) != "unknown" {
		t.Fatal("unbounded raw cause")
	}
}

func TestClosedHistoryIntegration(t *testing.T) {
	sinkDSN := os.Getenv("MADN_TELEMETRY_TEST_DSN")
	sinkAdmin := os.Getenv("MADN_TELEMETRY_TEST_ADMIN_DSN")
	sourceDSN := os.Getenv("MADN_RADIUS_TEST_DSN")
	sourceAdmin := os.Getenv("MADN_RADIUS_TEST_ADMIN_DSN")
	if sinkDSN == "" || sinkAdmin == "" || sourceDSN == "" || sourceAdmin == "" {
		t.Skip("private synthetic history databases unavailable")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 60*time.Second)
	defer cancel()
	connect := func(dsn, name string) *pgx.Conn {
		t.Helper()
		c, e := pgx.ParseConfig(dsn)
		check(t, e)
		if c.Database != name {
			t.Fatal("refusing non-test history DB")
		}
		p, e := pgx.ConnectConfig(ctx, c)
		check(t, e)
		return p
	}
	dst := connect(sinkAdmin, "madn_telemetry_test")
	defer dst.Close(ctx)
	src := connect(sourceAdmin, "madn_radius_test")
	defer src.Close(ctx)
	db, e := OpenPostgres(ctx, sinkDSN)
	check(t, e)
	defer db.Close()
	now := normalizedTime(time.Now())
	from := now.Add(-3 * time.Hour)
	until := from.Add(time.Hour)
	var count int
	check(t, src.QueryRow(ctx, "SELECT count(*) FROM public.radacct WHERE nasipaddress='192.0.2.33'").Scan(&count))
	if count != 0 {
		t.Fatal("history source scope must be empty")
	}
	insert := func(id, ip string, stop *time.Time, cause string) {
		t.Helper()
		_, e := src.Exec(ctx, "INSERT INTO public.radacct(acctuniqueid,acctsessionid,username,nasipaddress,acctstarttime,acctupdatetime,acctstoptime,acctsessiontime,acctinputoctets,acctoutputoctets,acctterminatecause) VALUES($1,'qa-session-' || $1,'qa-history-subscriber',$2::inet,$3,$4,$4,60,123,456,$5)", id, ip, from.Add(-time.Hour), stop, cause)
		check(t, e)
	}
	for i, id := range []string{"history-a", "history-b", "history-c", "history-d", "history-e"} {
		stop := from.Add(time.Duration(max(i-1, 0)) * time.Minute)
		insert(id, "192.0.2.33", &stop, "User-Request")
	}
	outside := from.Add(-time.Minute)
	insert("history-before", "192.0.2.33", &outside, "NAS-Reboot")
	insert("history-until", "192.0.2.33", &until, "NAS-Reboot")
	insert("history-other", "192.0.2.34", &from, "NAS-Reboot")
	insert("history-open", "192.0.2.33", nil, "")
	t.Setenv("QA_HISTORY_DSN", sourceDSN)
	t.Setenv("MADN_TELEMETRY_ID_KEY", base64.StdEncoding.EncodeToString(qaKey()))
	c := configFor(t, 1)
	c.Targets[0].Fixture = ""
	c.Targets[0].Source = "radius"
	c.Targets[0].OrganizationID = 7
	c.Targets[0].Radius = &RadiusTarget{DSNEnv: "QA_HISTORY_DSN", NASAddress: "192.0.2.33", CountersVerified: true}
	readers, e := NewReaders(c, true)
	check(t, e)
	defer readers.Close()
	stream := c.Targets[0].Stream
	q := HistoryRequest{Stream: stream, RunID: "00000000-0000-4000-8000-000000000101", From: from, Until: until}
	reader := readers.radius[stream.NASID]
	fp := reader.historyFingerprint(q)
	first, e := db.OpenHistory(ctx, q, fp)
	check(t, e)
	page, done, e := reader.ReadClosedPage(ctx, q, first.Cursor, 2)
	check(t, e)
	if done || len(page) != 2 || !page[0].Cursor.Stop.Equal(page[1].Cursor.Stop) || page[0].Cursor.ID >= page[1].Cursor.ID {
		t.Fatal("tie cursor not ordered")
	}
	state, e := db.CommitHistoryPage(ctx, q, fp, first, page, done)
	check(t, e)
	if state.RowsScanned != 2 || state.EvidenceInserted != 2 {
		t.Fatal("first page")
	}
	if _, e = db.CommitHistoryPage(ctx, q, fp, first, page, done); !errors.Is(e, ErrHistoryAdvanced) {
		t.Fatal("stale writer advanced checkpoint")
	}
	// Resume from a durable database checkpoint, one page at a time.
	state, e = readers.SyncHistory(ctx, db, q, 2, 1, 5*time.Second)
	check(t, e)
	if state.Complete || state.RowsScanned != 4 {
		t.Fatalf("unexpected resumed state %+v", state)
	}
	state, e = readers.SyncHistory(ctx, db, q, 2, 1, 5*time.Second)
	check(t, e)
	if !state.Complete || state.RowsScanned != 5 || state.EvidenceInserted != 5 {
		t.Fatalf("unexpected final state %+v", state)
	}
	state, e = readers.SyncHistory(ctx, db, q, 2, 1, 5*time.Second)
	check(t, e)
	if state.RowsScanned != 5 || state.EvidenceInserted != 5 {
		t.Fatal("completed run duplicated")
	}
	var down, up int64
	var cause string
	check(t, dst.QueryRow(ctx, "SELECT download_bytes,upload_bytes,terminate_cause FROM telemetry.closed_sessions WHERE organization_id=7 AND record_key=$1", page[0].Evidence.RecordKey).Scan(&down, &up, &cause))
	if down != 456 || up != 123 || cause != "user-request" {
		t.Fatal("direction or cause wrong")
	}
	bad := q
	bad.OrganizationID = 8
	if _, e = readers.SyncHistory(ctx, db, bad, 2, 1, time.Second); e == nil {
		t.Fatal("scope mismatch")
	}
	bad = q
	bad.Until = bad.Until.Add(time.Second)
	if _, e = db.OpenHistory(ctx, bad, fp); e == nil {
		t.Fatal("run window mismatch")
	}
	if _, e = db.OpenHistory(ctx, q, opaque(qaKey(), stream, "different-source")); e == nil {
		t.Fatal("source mismatch")
	}
	// Full window replay deduplicates already stored evidence.
	again := q
	again.RunID = "00000000-0000-4000-8000-000000000102"
	state, e = readers.SyncHistory(ctx, db, again, 2, 10, 5*time.Second)
	check(t, e)
	if !state.Complete || state.RowsScanned != 5 || state.EvidenceInserted != 0 {
		t.Fatal("rescan duplicates")
	}
	// Late stop within an old window and changed source evidence are captured on a new run.
	insert("history-late", "192.0.2.33", &from, "NAS reboot")
	_, e = src.Exec(ctx, "UPDATE public.radacct SET acctoutputoctets=789,acctterminatecause='Lost-Carrier' WHERE acctuniqueid='history-a'")
	check(t, e)
	again.RunID = "00000000-0000-4000-8000-000000000103"
	state, e = readers.SyncHistory(ctx, db, again, 2, 10, 5*time.Second)
	check(t, e)
	if !state.Complete || state.RowsScanned != 6 || state.EvidenceInserted != 2 {
		t.Fatal("late row/correction missing")
	}
	check(t, dst.QueryRow(ctx, "SELECT count(*) FROM telemetry.closed_session_evidence WHERE organization_id=7").Scan(&count))
	if count != 7 {
		t.Fatal(count)
	}
	check(t, dst.QueryRow(ctx, "SELECT count(*) FROM telemetry.closed_sessions WHERE organization_id=7").Scan(&count))
	if count != 6 {
		t.Fatal("conflicting versions counted as sessions")
	}
	check(t, dst.QueryRow(ctx, "SELECT count(*) FROM telemetry.closed_sessions WHERE organization_id=7 AND quality='conflict' AND download_bytes IS NULL AND upload_bytes IS NULL").Scan(&count))
	if count != 1 {
		t.Fatal("ambiguous totals exposed")
	}
	// A malformed source page must not be skipped.
	stop := from.Add(5 * time.Minute)
	insert("history-malformed", "192.0.2.33", &stop, "Idle-Timeout")
	_, e = src.Exec(ctx, "UPDATE public.radacct SET acctstarttime=NULL WHERE acctuniqueid='history-malformed'")
	check(t, e)
	again.RunID = "00000000-0000-4000-8000-000000000104"
	state, e = readers.SyncHistory(ctx, db, again, 10, 1, 5*time.Second)
	if e == nil || state.RowsScanned != 0 {
		t.Fatal("malformed source was skipped")
	}
	persisted, e := db.OpenHistory(ctx, again, fp)
	check(t, e)
	if persisted.RowsScanned != 0 {
		t.Fatal("malformed page moved checkpoint")
	}
	_, e = src.Exec(ctx, "UPDATE public.radacct SET acctstarttime=$1 WHERE acctuniqueid='history-malformed'", from.Add(-time.Hour))
	check(t, e)
	// Force destination failure mid-page, including a genuinely new valid row.
	stop2 := from.Add(4 * time.Minute)
	insert("history-atomic", "192.0.2.33", &stop2, "Admin-Reset")
	reject := opaque(qaKey(), stream, "radius-record", "history-malformed")
	_, e = dst.Exec(ctx, "ALTER TABLE telemetry.closed_session_evidence ADD CONSTRAINT qa_history_reject CHECK (record_key <> '"+reject+"')")
	check(t, e)
	state, e = readers.SyncHistory(ctx, db, again, 10, 1, 5*time.Second)
	if e == nil || state.RowsScanned != 0 {
		t.Fatal("failed destination page acknowledged")
	}
	persisted, e = db.OpenHistory(ctx, again, fp)
	check(t, e)
	if persisted.RowsScanned != 0 {
		t.Fatal("failed page moved checkpoint")
	}
	check(t, dst.QueryRow(ctx, "SELECT count(*) FROM telemetry.closed_session_evidence WHERE organization_id=7").Scan(&count))
	if count != 7 {
		t.Fatal("partial history insert")
	}
	_, e = dst.Exec(ctx, "ALTER TABLE telemetry.closed_session_evidence DROP CONSTRAINT qa_history_reject")
	check(t, e)
	state, e = readers.SyncHistory(ctx, db, again, 10, 1, 5*time.Second)
	check(t, e)
	if !state.Complete || state.RowsScanned != 8 || state.EvidenceInserted != 2 {
		t.Fatalf("resume failed %+v", state)
	}
	// Reuse the active-session generation calculation and preserve the final source cause.
	var match string
	check(t, dst.QueryRow(ctx, "SELECT session_key FROM telemetry.closed_sessions WHERE organization_id=7 AND record_key=$1", opaque(qaKey(), stream, "radius-record", "history-b")).Scan(&match))
	if match != opaque(qaKey(), stream, "radius-session", "history-b", "qa-history-subscriber", from.Add(-time.Hour).Format(time.RFC3339Nano)) {
		t.Fatal("history generation differs from active reader")
	}
	writer, e := pgx.Connect(ctx, sinkDSN)
	check(t, e)
	defer writer.Close(ctx)
	if _, e = writer.Exec(ctx, "DELETE FROM telemetry.closed_session_evidence WHERE false"); e == nil {
		t.Fatal("writer can erase evidence")
	}
	if _, e = writer.Exec(ctx, "UPDATE telemetry.closed_session_evidence SET upload_bytes=0 WHERE false"); e == nil {
		t.Fatal("writer can rewrite evidence")
	}
	if _, e = writer.Exec(ctx, "UPDATE telemetry.history_runs SET organization_id=8 WHERE false"); e == nil {
		t.Fatal("writer can change scope")
	}
	check(t, src.QueryRow(ctx, "SELECT count(*) FROM public.radacct WHERE acctuniqueid LIKE 'history-%'").Scan(&count))
	if count != 12 {
		t.Fatalf("source count %d", count)
	}
}
