package telemetry

import (
	"context"
	"fmt"
	"math/big"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/jackc/pgx/v5"
)

func TestNOCPostgresIntegration(t *testing.T) {
	readDSN, adminDSN, writerDSN := os.Getenv("MADN_NOC_TEST_READER_DSN"), os.Getenv("MADN_NOC_TEST_ADMIN_DSN"), os.Getenv("MADN_TELEMETRY_TEST_DSN")
	if readDSN == "" || adminDSN == "" || writerDSN == "" {
		t.Skip("isolated NOC DB not configured")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 45*time.Second)
	defer cancel()
	cfg, e := pgx.ParseConfig(adminDSN)
	check(t, e)
	if cfg.Database != "madn_telemetry_test" {
		t.Fatal("refusing non-test NOC DB")
	}
	admin, e := pgx.ConnectConfig(ctx, cfg)
	check(t, e)
	defer admin.Close(ctx)
	var count int
	check(t, admin.QueryRow(ctx, "SELECT count(*) FROM telemetry.polls WHERE organization_id=812").Scan(&count))
	if count != 0 {
		t.Fatal("NOC organization must start empty")
	}
	reader, e := OpenNOC(ctx, readDSN)
	check(t, e)
	defer reader.Close()
	writer, e := OpenPostgres(ctx, writerDSN)
	check(t, e)
	defer writer.Close()
	var ro string
	check(t, reader.pool.QueryRow(ctx, "SHOW transaction_read_only").Scan(&ro))
	if ro != "on" {
		t.Fatal("connection not read-only")
	}
	if _, e = reader.pool.Exec(ctx, "DELETE FROM telemetry.polls WHERE false"); e == nil {
		t.Fatal("reader deleted or has write rights")
	}
	if _, e = reader.pool.Exec(ctx, "INSERT INTO telemetry.schema_version(version) VALUES (3)"); e == nil {
		t.Fatal("reader inserted schema row")
	}

	scope := NOCScope{OrganizationID: 812, NASID: "00000000-0000-4000-8000-000000000812", Source: "routeros"}
	akey, bkey := strings.Repeat("a", 64), strings.Repeat("b", 64)
	base := normalizedTime(time.Now()).Add(-90 * time.Minute).Truncate(5 * time.Minute)
	makePoll := func(at time.Time, dn, up, uptime, large int64) Snapshot {
		return Snapshot{Stream: Stream{OrganizationID: scope.OrganizationID, NASID: scope.NASID, Source: scope.Source},
			Observation: Observation{ObservedAt: at, State: "complete", Sessions: []Session{
				{SessionKey: "qa-a", SubscriberKey: akey, UptimeSeconds: ptr(uptime), DownloadBytes: ptr(dn), UploadBytes: ptr(up)},
				{SessionKey: "qa-big1", SubscriberKey: bkey, UptimeSeconds: ptr(uptime), DownloadBytes: ptr(large), UploadBytes: ptr(0)},
				{SessionKey: "qa-big2", SubscriberKey: bkey, UptimeSeconds: ptr(uptime), DownloadBytes: ptr(large), UploadBytes: ptr(0)},
			}}, FreshnessMS: 90000, MaxGapMS: 360000}
	}
	put := func(s Snapshot) { t.Helper(); check(t, writer.Ingest(ctx, s)) }
	a := makePoll(base, 1000, 200, 60, 0)
	b := makePoll(base.Add(5*time.Minute), 1800, 300, 360, 6000000000000000000)
	c := makePoll(base.Add(10*time.Minute), 2500, 400, 660, 6000000000000000000)
	d := makePoll(base.Add(20*time.Minute), 3100, 500, 1260, 6000000000000000000)
	put(a)
	put(c)
	put(b) // deliberately out of order
	outage := makePoll(base.Add(15*time.Minute), 0, 0, 0, 0)
	outage.Sessions = nil
	outage.State = "error"
	outage.Reason = "timeout"
	put(outage)
	put(d)
	other := b
	other.OrganizationID = 813
	put(other)
	other = b
	other.Source = "radius"
	put(other)
	other = b
	other.NASID = "00000000-0000-4000-8000-000000000813"
	put(other)

	h, e := reader.LatestPoll(ctx, scope, d.ObservedAt.Add(30*time.Second))
	check(t, e)
	if h.Freshness != "fresh" || h.ObservationStatus != "observed" || h.State != "complete" || h.ReportedRows == nil || *h.ReportedRows != 3 {
		t.Fatalf("bad fresh status %+v", h)
	}
	h, e = reader.LatestPoll(ctx, scope, time.Now())
	check(t, e)
	if h.Freshness != "stale" || h.ObservationStatus != "unknown" {
		t.Fatalf("bad stale status %+v", h)
	}
	missing := scope
	missing.NASID = "00000000-0000-4000-8000-000000000899"
	h, e = reader.LatestPoll(ctx, missing, time.Now())
	check(t, e)
	if h.State != "missing" || h.ReportedRows != nil || h.ObservationStatus != "unknown" {
		t.Fatalf("invented missing NAS %+v", h)
	}

	until := base.Add(25 * time.Minute)
	points, e := reader.Traffic(ctx, scope, akey, base, until)
	check(t, e)
	var down, up, valid, gaps, first int64
	for _, x := range points {
		valid += x.ValidIntervals
		gaps += x.Gap
		first += x.First
		if x.DownloadBytes != nil {
			var n int64
			_, e = fmt.Sscan(*x.DownloadBytes, &n)
			check(t, e)
			down += n
		}
		if x.UploadBytes != nil {
			var n int64
			_, e = fmt.Sscan(*x.UploadBytes, &n)
			check(t, e)
			up += n
		}
	}
	if len(points) != 4 || down != 1500 || up != 200 || valid != 2 || gaps != 1 || first != 1 {
		t.Fatalf("wrong traffic %d %d/%d valid%d gap%d first%d", len(points), down, up, valid, gaps, first)
	}
	narrow, e := reader.Traffic(ctx, scope, akey, base.Add(5*time.Minute), until)
	check(t, e)
	down = 0
	var excluded int64
	for _, x := range narrow {
		excluded += x.BoundaryExcluded
		if x.DownloadBytes != nil {
			var n int64
			_, e = fmt.Sscan(*x.DownloadBytes, &n)
			check(t, e)
			down += n
		}
	}
	if down != 700 || excluded != 1 {
		t.Fatalf("boundary overcount %d excluded %d", down, excluded)
	}
	huge, e := reader.Traffic(ctx, scope, bkey, base, until)
	check(t, e)
	total := new(big.Int)
	for _, x := range huge {
		if x.DownloadBytes != nil {
			v, ok := new(big.Int).SetString(*x.DownloadBytes, 10)
			if !ok {
				t.Fatal("bad numeric")
			}
			total.Add(total, v)
		}
	}
	if total.String() != "12000000000000000000" {
		t.Fatalf("overflow or double count: %s", total)
	}
	radius := scope
	radius.Source = "radius"
	rp, e := reader.Traffic(ctx, radius, akey, base, until)
	check(t, e)
	if len(rp) != 1 || rp[0].DownloadBytes != nil {
		t.Fatalf("source overlap %+v", rp)
	}
	wrongOrg := scope
	wrongOrg.OrganizationID = 813
	op, e := reader.Traffic(ctx, wrongOrg, akey, base, until)
	check(t, e)
	if len(op) != 1 || op[0].DownloadBytes != nil {
		t.Fatal("tenant overlap")
	}
	wrongNAS := scope
	wrongNAS.NASID = "00000000-0000-4000-8000-000000000813"
	np, e := reader.Traffic(ctx, wrongNAS, akey, base, until)
	check(t, e)
	if len(np) != 1 || np[0].DownloadBytes != nil {
		t.Fatal("NAS overlap")
	}
	if _, e = reader.Traffic(ctx, scope, "raw-user", base, until); e == nil {
		t.Fatal("raw username accepted")
	}
	if _, e = reader.Traffic(ctx, scope, akey, base.Add(-25*time.Hour), until); e == nil {
		t.Fatal("unbounded range accepted")
	}

	partial := makePoll(base.Add(25*time.Minute), 0, 0, 0, 0)
	partial.State = "partial"
	partial.Reason = "incomplete"
	partial.Sessions = nil
	put(partial)
	h, e = reader.LatestPoll(ctx, scope, partial.ObservedAt.Add(time.Second))
	check(t, e)
	if h.State != "partial" || h.Freshness != "fresh" || h.ObservationStatus != "unknown" {
		t.Fatalf("partial was presented online %+v", h)
	}

	historyFrom, historyTo := base.Add(-5*time.Minute), base.Add(30*time.Minute)
	insert := func(org int64, nas, sub string, rec, hash, minute int, dl int64) {
		t.Helper()
		_, err := admin.Exec(ctx, "INSERT INTO telemetry.closed_session_evidence (organization_id,nas_id,record_key,session_key,subscriber_key,evidence_sha256,started_at,stopped_at,duration_seconds,download_bytes,upload_bytes,terminate_cause) VALUES ($1,$2::uuid,$3,$4,$5,$6,$7,$8,60,$9,10,'user-request')",
			org, nas, fmt.Sprintf("%064x", rec), strings.Repeat("c", 64), sub, fmt.Sprintf("%064x", hash), base.Add(-time.Hour), base.Add(time.Duration(minute)*time.Minute), dl)
		check(t, err)
	}
	for _, v := range []struct{ rec, hash, minute int }{{1, 101, 5}, {2, 102, 5}, {3, 103, 10}, {4, 104, 15}, {5, 105, 20}} {
		insert(812, scope.NASID, akey, v.rec, v.hash, v.minute, int64(v.rec*100))
	}
	insert(812, scope.NASID, akey, 4, 204, 15, 999) // conflicting version, never double-count
	insert(813, scope.NASID, akey, 6, 106, 20, 200)
	insert(812, "00000000-0000-4000-8000-000000000813", akey, 7, 107, 20, 200)
	insert(812, scope.NASID, strings.Repeat("d", 64), 8, 108, 20, 200)
	histScope := scope
	histScope.Source = "radius"
	var cur *NOCHistoryCursor
	var got []NOCHistoryItem
	for i := 0; i < 4; i++ {
		page, err := reader.ClosedSessions(ctx, histScope, akey, historyFrom, historyTo, 2, cur)
		check(t, err)
		got = append(got, page.Items...)
		cur = page.Next
		if cur == nil {
			break
		}
	}
	want := []int{5, 4, 3, 1, 2}
	if len(got) != 5 || cur != nil {
		t.Fatalf("pagination count %d cursor %v", len(got), cur)
	}
	for i, id := range want {
		if got[i].RecordKey != fmt.Sprintf("%064x", id) {
			t.Fatalf("history order at %d %s", i, got[i].RecordKey)
		}
	}
	conflict := got[1]
	if conflict.Quality != "conflict" || conflict.EvidenceVersions != 2 || conflict.StartedAt != nil || conflict.StoppedAt != nil || conflict.DownloadBytes != nil || conflict.UploadBytes != nil || conflict.TerminateCause != nil {
		t.Fatalf("conflict leaked ambiguous evidence %+v", conflict)
	}
	if got[0].Quality != "reported" || got[0].DownloadBytes == nil || *got[0].DownloadBytes != 500 {
		t.Fatal("valid history not returned")
	}
	empty, e := reader.ClosedSessions(ctx, histScope, strings.Repeat("e", 64), historyFrom, historyTo, 10, nil)
	check(t, e)
	if len(empty.Items) != 0 {
		t.Fatal("subscriber history leaked")
	}
	otherHistory := histScope
	otherHistory.OrganizationID = 813
	oth, e := reader.ClosedSessions(ctx, otherHistory, akey, historyFrom, historyTo, 10, nil)
	check(t, e)
	if len(oth.Items) != 1 {
		t.Fatal("tenant history scope failed")
	}
	if _, e = reader.ClosedSessions(ctx, scope, akey, historyFrom, historyTo, 5, nil); e == nil {
		t.Fatal("RouterOS history request accepted")
	}
	if _, e = reader.ClosedSessions(ctx, histScope, akey, historyFrom, historyTo, 5, &NOCHistoryCursor{LastReportedStop: historyTo, RecordKey: got[0].RecordKey}); e == nil {
		t.Fatal("invalid cursor accepted")
	}
	t.Logf("NOC PostgreSQL PASS: observed bytes 1500/200 with gap, huge numeric 12000000000000000000, scoped keyset history 5 rows with conflict")
}
