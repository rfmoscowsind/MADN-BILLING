package telemetry

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/jackc/pgx/v5"
)

func TestNOCBridgeRequestBoundaries(t *testing.T) {
	now := normalizedTime(time.Now())
	base := map[string]any{
		"operation": "traffic", "organization_id": 815,
		"nas_id": "00000000-0000-4000-8000-000000000815", "source": "routeros",
		"username": "synthetic-service", "ownership_start": now.Add(-2 * time.Hour),
		"from": now.Add(-time.Hour), "until": now,
	}
	encode := func(v any) string {
		t.Helper()
		b, err := json.Marshal(v)
		check(t, err)
		return string(b)
	}
	if _, err := DecodeNOCBridgeRequest(strings.NewReader(encode(base))); err != nil {
		t.Fatal(err)
	}
	for _, modify := range []func(map[string]any){
		func(v map[string]any) { v["subscriber_key"] = strings.Repeat("a", 64) },
		func(v map[string]any) { v["dsn"] = "not-a-client-option" },
		func(v map[string]any) { v["operation"] = "query" },
		func(v map[string]any) { v["organization_id"] = 0 },
		func(v map[string]any) { v["source"] = "radius,routeros" },
		func(v map[string]any) { v["nas_id"] = "other" },
		func(v map[string]any) { v["username"] = "untrusted\nidentity" },
		func(v map[string]any) { v["username"] = strings.Repeat("x", 513) },
		func(v map[string]any) { delete(v, "ownership_start") },
		func(v map[string]any) { v["ownership_start"] = now },
		func(v map[string]any) { v["ownership_start"] = now.Add(-2*time.Hour + time.Nanosecond) },
		func(v map[string]any) { v["from"] = now.Add(-25 * time.Hour) },
		func(v map[string]any) { v["until"] = now.Add(time.Minute) },
		func(v map[string]any) { v["limit"] = 100 },
		func(v map[string]any) { v["operation"] = "health" },
		func(v map[string]any) { v["operation"] = "history"; v["limit"] = 10 },
		func(v map[string]any) { v["operation"] = "history"; v["source"] = "radius"; v["limit"] = 101 },
		func(v map[string]any) {
			v["operation"] = "history"
			v["source"] = "radius"
			v["limit"] = 10
			v["cursor"] = map[string]any{"last_reported_stop": now, "record_key": strings.Repeat("a", 64)}
		},
	} {
		candidate := make(map[string]any, len(base))
		for k, v := range base {
			candidate[k] = v
		}
		modify(candidate)
		if _, err := DecodeNOCBridgeRequest(strings.NewReader(encode(candidate))); err == nil {
			t.Fatalf("accepted invalid protocol request: %v", candidate)
		}
	}
	for _, invalid := range []string{"null", "[]", "{}", encode(base) + " {}", strings.Repeat(" ", MaxNOCRequestBytes) + encode(base)} {
		if _, err := DecodeNOCBridgeRequest(strings.NewReader(invalid)); err == nil {
			t.Fatal("accepted invalid or unbounded JSON input")
		}
	}
	health := `{"operation":"health","organization_id":815,"nas_id":"00000000-0000-4000-8000-000000000815","source":"radius"}`
	if _, err := DecodeNOCBridgeRequest(strings.NewReader(health)); err != nil {
		t.Fatal(err)
	}
	base["operation"], base["source"], base["limit"] = "history", "radius", 2
	base["cursor"] = map[string]any{"last_reported_stop": now.Add(-time.Minute), "record_key": strings.Repeat("a", 64)}
	if _, err := DecodeNOCBridgeRequest(strings.NewReader(encode(base))); err != nil {
		t.Fatal(err)
	}
	var out bytes.Buffer
	if err := RunNOCBridge(context.Background(), strings.NewReader(encode(base)), &out, "invalid", "invalid"); err == nil || out.Len() != 0 {
		t.Fatal("invalid configuration returned a response")
	}
}

func TestNOCHistoryWirePrecisionAndNulls(t *testing.T) {
	at := time.Date(2026, 1, 1, 0, 0, 0, 0, time.UTC)
	page := NOCHistoryPage{Items: []NOCHistoryItem{
		{RecordKey: strings.Repeat("a", 64), LastReportedStop: at, Quality: "reported", EvidenceVersions: 1,
			DownloadBytes: ptr(9223372036854775807), UploadBytes: ptr(9007199254740993)},
		{RecordKey: strings.Repeat("b", 64), LastReportedStop: at, Quality: "conflict", EvidenceVersions: 2},
	}}
	body, err := json.Marshal(historyResponse(page))
	check(t, err)
	var wire struct {
		Items []map[string]any `json:"items"`
		Next  any              `json:"next"`
	}
	check(t, json.Unmarshal(body, &wire))
	if wire.Items[0]["download_bytes"] != "9223372036854775807" || wire.Items[0]["upload_bytes"] != "9007199254740993" || wire.Next != nil {
		t.Fatal("wire format rounded byte counters or fabricated cursor")
	}
	for _, field := range []string{"started_at", "stopped_at", "duration_seconds", "download_bytes", "upload_bytes", "terminate_cause"} {
		value, exists := wire.Items[1][field]
		if !exists || value != nil {
			t.Fatalf("conflict field %s must remain explicit null", field)
		}
	}
}

func TestNOCBridgePostgresIntegration(t *testing.T) {
	readDSN, adminDSN, writerDSN := os.Getenv("MADN_NOC_TEST_READER_DSN"), os.Getenv("MADN_NOC_TEST_ADMIN_DSN"), os.Getenv("MADN_TELEMETRY_TEST_DSN")
	if readDSN == "" || adminDSN == "" || writerDSN == "" {
		t.Skip("isolated NOC DB not configured")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 40*time.Second)
	defer cancel()
	cfg, err := pgx.ParseConfig(adminDSN)
	check(t, err)
	if cfg.Database != "madn_telemetry_test" {
		t.Fatal("refusing non-test NOC DB")
	}
	admin, err := pgx.ConnectConfig(ctx, cfg)
	check(t, err)
	defer admin.Close(ctx)
	var existing int
	check(t, admin.QueryRow(ctx, `SELECT
		(SELECT count(*) FROM telemetry.polls WHERE organization_id=815)+
		(SELECT count(*) FROM telemetry.closed_session_evidence WHERE organization_id=815)`).Scan(&existing))
	if existing != 0 {
		t.Fatal("NOC bridge organization must start empty")
	}
	writer, err := OpenPostgres(ctx, writerDSN)
	check(t, err)
	defer writer.Close()
	key := bytes.Repeat([]byte{42}, 32) // synthetic fixture, never a deployed identity key
	encodedKey := base64.StdEncoding.EncodeToString(key)
	stream := Stream{OrganizationID: 815, NASID: "00000000-0000-4000-8000-000000000815", Source: "routeros"}
	username := "synthetic-bound-service"
	base := normalizedTime(time.Now()).Add(-2 * time.Hour).Truncate(5 * time.Minute)
	until := base.Add(10 * time.Minute)
	put := func(at time.Time, dn, up, uptime int64) {
		t.Helper()
		check(t, writer.Ingest(ctx, Snapshot{Stream: stream,
			Observation: Observation{ObservedAt: at, State: "complete", Sessions: []Session{{
				SessionKey: "synthetic-bridge-session", SubscriberKey: opaque(key, stream, "subscriber", username),
				UptimeSeconds: ptr(uptime), DownloadBytes: ptr(dn), UploadBytes: ptr(up),
			}}}, FreshnessMS: 90000, MaxGapMS: 90000}))
	}
	put(base.Add(-30*time.Second), 1000, 100, 30)
	put(base.Add(30*time.Second), 2000, 200, 90)
	put(base.Add(time.Minute), 3000, 300, 120)
	run := func(request NOCBridgeRequest) []byte {
		t.Helper()
		input, err := json.Marshal(request)
		check(t, err)
		var output bytes.Buffer
		check(t, RunNOCBridge(ctx, bytes.NewReader(input), &output, readDSN, encodedKey))
		if strings.Contains(output.String(), username) || strings.Contains(output.String(), encodedKey) || strings.Contains(output.String(), "subscriber_key") {
			t.Fatal("bridge exposed private query identity")
		}
		return output.Bytes()
	}
	request := NOCBridgeRequest{Operation: "traffic", OrganizationID: stream.OrganizationID, NASID: stream.NASID, Source: stream.Source,
		Username: username, OwnershipStart: &base, From: &base, Until: &until}
	var traffic struct {
		Data nocTrafficResponse `json:"data"`
	}
	check(t, json.Unmarshal(run(request), &traffic))
	if len(traffic.Data.Buckets) != 1 || traffic.Data.IntervalSeconds != 300 ||
		traffic.Data.Buckets[0].BoundaryExcluded != 1 || traffic.Data.Buckets[0].ValidIntervals != 1 ||
		traffic.Data.Buckets[0].DownloadBytes == nil || *traffic.Data.Buckets[0].DownloadBytes != "1000" ||
		traffic.Data.Buckets[0].UploadBytes == nil || *traffic.Data.Buckets[0].UploadBytes != "100" {
		t.Fatalf("bridge leaked preownership traffic or failed derivation: %+v", traffic)
	}
	request.Username = "different-service"
	check(t, json.Unmarshal(run(request), &traffic))
	if len(traffic.Data.Buckets) != 0 {
		t.Fatal("bridge exposed another subscriber")
	}
	request = NOCBridgeRequest{Operation: "health", OrganizationID: 815, NASID: stream.NASID, Source: "routeros"}
	var health struct {
		Data NOCPollHealth `json:"data"`
	}
	check(t, json.Unmarshal(run(request), &health))
	if health.Data.Freshness != "stale" || health.Data.ObservationStatus != "unknown" || health.Data.ReportedRows == nil || *health.Data.ReportedRows != 1 {
		t.Fatal("bridge health fabricated current online state")
	}

	radius := stream
	radius.Source = "radius"
	owner := opaque(key, radius, "subscriber", username)
	other := opaque(key, radius, "subscriber", "different-service")
	insert := func(record, revision int, subscriber string, start, stop time.Time, down int64) {
		t.Helper()
		_, err := admin.Exec(ctx, `INSERT INTO telemetry.closed_session_evidence
			(organization_id,nas_id,record_key,session_key,subscriber_key,evidence_sha256,
			started_at,stopped_at,duration_seconds,download_bytes,upload_bytes,terminate_cause)
			VALUES (815,$1::uuid,$2,$3,$4,$5,$6,$7,60,$8,0,'user-request')`,
			stream.NASID, fmt.Sprintf("%064x", record), strings.Repeat("c", 64), subscriber,
			fmt.Sprintf("%064x", revision), start, stop, down)
		check(t, err)
	}
	start, stop := base.Add(time.Minute), base.Add(6*time.Minute)
	insert(1, 101, owner, base.Add(-time.Hour), stop, 100000) // starts before ownership
	insert(2, 102, owner, start, stop, 9007199254740993)
	insert(3, 103, owner, start, stop, 300)
	insert(3, 203, owner, start, stop, 301) // conflicting values remain redacted
	insert(4, 104, owner, start, stop, 400)
	insert(4, 204, owner, base.Add(-time.Hour), stop, 401) // conflicting start excludes whole record
	insert(5, 105, owner, start, stop, 500)
	insert(5, 205, other, start, stop, 501) // conflicting owner excludes whole record
	insert(6, 106, owner, start, base.Add(7*time.Minute), 600)
	from := base.Add(5 * time.Minute) // date filter must not become ownership start
	request = NOCBridgeRequest{Operation: "history", OrganizationID: 815, NASID: stream.NASID, Source: "radius",
		Username: username, OwnershipStart: &base, From: &from, Until: &until, Limit: 1}
	var items []nocHistoryResponseItem
	for i := 0; i < 4; i++ {
		var page struct {
			Data nocHistoryResponse `json:"data"`
		}
		check(t, json.Unmarshal(run(request), &page))
		items = append(items, page.Data.Items...)
		request.Cursor = page.Data.Next
		if request.Cursor == nil {
			break
		}
	}
	if len(items) != 3 || request.Cursor != nil || items[0].RecordKey != fmt.Sprintf("%064x", 6) ||
		items[1].RecordKey != fmt.Sprintf("%064x", 2) || items[2].RecordKey != fmt.Sprintf("%064x", 3) {
		t.Fatalf("owned history or keyset pagination wrong: %+v", items)
	}
	if items[1].DownloadBytes == nil || *items[1].DownloadBytes != "9007199254740993" || items[2].Quality != "conflict" ||
		items[2].DownloadBytes != nil || items[2].StartedAt != nil || items[2].TerminateCause != nil {
		t.Fatal("owned history precision or conflict redaction failed")
	}
	request.Username, request.Cursor = "unbound-service", nil
	var empty struct {
		Data nocHistoryResponse `json:"data"`
	}
	check(t, json.Unmarshal(run(request), &empty))
	if len(empty.Data.Items) != 0 || empty.Data.Next != nil {
		t.Fatal("history ownership scope failed")
	}
	t.Log("NOC bridge PostgreSQL PASS: source HMAC, 1000/100 owned traffic, start/owner conflict exclusions, exact decimal bytes, keyset pages")
}

func TestNOCBoundedTrafficParity(t *testing.T) {
	readDSN, writerDSN := os.Getenv("MADN_NOC_TEST_READER_DSN"), os.Getenv("MADN_TELEMETRY_TEST_DSN")
	if readDSN == "" || writerDSN == "" {
		t.Skip("isolated NOC DB not configured")
	}
	cfg, err := pgx.ParseConfig(readDSN)
	check(t, err)
	if cfg.Database != "madn_telemetry_test" {
		t.Fatal("refusing non-test NOC DB")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 45*time.Second)
	defer cancel()
	reader, err := OpenNOC(ctx, readDSN)
	check(t, err)
	defer reader.Close()
	var count int
	check(t, reader.pool.QueryRow(ctx, "SELECT count(*) FROM telemetry.polls WHERE organization_id=816").Scan(&count))
	if count != 0 {
		t.Fatal("traffic parity organization must start empty")
	}
	writer, err := OpenPostgres(ctx, writerDSN)
	check(t, err)
	defer writer.Close()
	base := normalizedTime(time.Now()).Add(-4 * time.Hour).Truncate(5 * time.Minute)
	owner, other := strings.Repeat("a", 64), strings.Repeat("b", 64)
	nas := "00000000-0000-4000-8000-000000000816"
	at := func(seconds int) time.Time { return base.Add(time.Duration(seconds) * time.Second) }
	timestamp := func(seconds int) *time.Time { value := at(seconds); return &value }

	// The immutable SQL view remains the independent classification oracle.
	reference := func(scope NOCScope, from, until time.Time) []NOCTrafficBucket {
		t.Helper()
		rows, err := reader.pool.Query(ctx, `
			WITH scoped AS (
				SELECT date_bin(interval '5 minutes',observed_at,timestamptz '2000-01-01 00:00:00+00') AS bucket,
					quality,download_delta_bytes,upload_delta_bytes,
					(quality='ok' AND previous_counter_at >= $5::timestamptz
					 AND counter_at < $6::timestamptz AND counter_at > previous_counter_at) AS accepted
				FROM telemetry.session_intervals
				WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND subscriber_key=$4
				  AND observed_at >= $5 AND observed_at < $6
			)
			SELECT bucket,count(*)::bigint,
				count(*) FILTER (WHERE accepted)::bigint,
				count(*) FILTER (WHERE quality='repeat')::bigint,
				count(*) FILTER (WHERE quality='first')::bigint,
				count(*) FILTER (WHERE quality='gap')::bigint,
				count(*) FILTER (WHERE quality='reset')::bigint,
				count(*) FILTER (WHERE quality='unknown')::bigint,
				count(*) FILTER (WHERE quality='ok' AND NOT accepted)::bigint,
				(sum(download_delta_bytes) FILTER (WHERE accepted))::text,
				(sum(upload_delta_bytes) FILTER (WHERE accepted))::text
			FROM scoped GROUP BY bucket ORDER BY bucket LIMIT 290`,
			scope.OrganizationID, scope.NASID, scope.Source, owner, from, until)
		check(t, err)
		defer rows.Close()
		out := make([]NOCTrafficBucket, 0)
		for rows.Next() {
			var b NOCTrafficBucket
			check(t, rows.Scan(&b.BucketUTC, &b.Samples, &b.ValidIntervals, &b.Repeated, &b.First,
				&b.Gap, &b.Reset, &b.Unknown, &b.BoundaryExcluded, &b.DownloadBytes, &b.UploadBytes))
			b.BucketUTC = b.BucketUTC.UTC()
			out = append(out, b)
		}
		check(t, rows.Err())
		return out
	}
	coverage := map[string]int64{}
	for _, source := range []string{"routeros", "radius"} {
		stream := Stream{OrganizationID: 816, NASID: nas, Source: source}
		var snapshots []Snapshot
		for i := 0; i < 28; i++ {
			seconds := i * 60
			if i >= 24 {
				seconds += 120 // a real poll gap, not just a missing session
			}
			start := timestamp(-3600)
			if i >= 9 {
				start = timestamp(400)
			}
			sample := Session{SessionKey: "parity-session", SubscriberKey: owner,
				StartedAt: start, SampledAt: timestamp(seconds),
				UptimeSeconds: ptr(int64(1000 + seconds)), DownloadBytes: ptr(int64(1000 + i*100)), UploadBytes: ptr(int64(100 + i*10))}
			s := Snapshot{Stream: stream, Observation: Observation{ObservedAt: at(seconds), State: "complete", Sessions: []Session{sample}},
				FreshnessMS: 90000, MaxGapMS: 90000}
			switch i {
			case 2:
				s.Sessions = []Session{{SessionKey: "unrelated-session", SubscriberKey: other}}
			case 4:
				s.State, s.Reason = "partial", "incomplete"
			case 6:
				s.State, s.Reason, s.Sessions = "error", "timeout", nil
			case 8:
				s.Sessions[0].DownloadBytes, s.Sessions[0].UploadBytes, s.Sessions[0].UptimeSeconds = ptr(50), ptr(5), ptr(50)
			case 11:
				s.Sessions[0].SubscriberKey = other // same session key, different subscriber
			case 13:
				s.Sessions[0].SampledAt = nil // unknown for RADIUS, observed_at fallback for RouterOS
			case 14:
				s.Sessions[0].SampledAt = timestamp(780)
				s.Sessions[0].DownloadBytes, s.Sessions[0].UploadBytes, s.Sessions[0].UptimeSeconds = ptr(2300), ptr(230), ptr(1780)
			case 15:
				s.Sessions[0].SampledAt = timestamp(780) // stale source timestamp
			case 16:
				s.Sessions[0].SampledAt = timestamp(930)
			case 17:
				s.Sessions[0].SampledAt = timestamp(1010)
			case 18:
				s.Sessions[0].SampledAt = timestamp(1010)
				s.Sessions[0].DownloadBytes, s.Sessions[0].UploadBytes, s.Sessions[0].UptimeSeconds = ptr(2700), ptr(270), ptr(2020)
			case 19:
				s.Sessions[0].SampledAt = timestamp(1130)
				s.Sessions[0].DownloadBytes, s.Sessions[0].UploadBytes, s.Sessions[0].UptimeSeconds = ptr(2700), ptr(270), ptr(2020)
			case 20:
				s.Sessions[0].SampledAt = timestamp(1120) // source time moved backwards, still fresh
			case 21:
				s.Sessions[0].DownloadBytes = nil
			case 25:
				s.Sessions[0].SampledAt = timestamp(1580) // next source delta exceeds max gap while poll delta does not
			case 27:
				s.Sessions[0].SampledAt = timestamp(1680) // equal source time with changed counters => unknown
			}
			snapshots = append(snapshots, s)
		}
		// Arrival order must not become the predecessor order.
		for i := len(snapshots) - 1; i >= 0; i-- {
			check(t, writer.Ingest(ctx, snapshots[i]))
		}
		scope := NOCScope{OrganizationID: 816, NASID: nas, Source: source}
		for _, window := range [][2]int{
			{0, 1800}, {60, 1800}, {120, 1800}, {360, 1800}, {660, 1800},
			{1080, 1800}, {1560, 1800}, {25, 600}, {1800, 1860},
		} {
			from, until := at(window[0]), at(window[1])
			got, err := reader.Traffic(ctx, scope, owner, from, until)
			check(t, err)
			want := reference(scope, from, until)
			gb, err := json.Marshal(got)
			check(t, err)
			wb, err := json.Marshal(want)
			check(t, err)
			if !bytes.Equal(gb, wb) {
				t.Fatalf("bounded parity failed source=%s window=%v\ngot=%s\nwant=%s", source, window, gb, wb)
			}
			for _, b := range got {
				coverage["valid"] += b.ValidIntervals
				coverage["first"] += b.First
				coverage["gap"] += b.Gap
				coverage["reset"] += b.Reset
				coverage["repeat"] += b.Repeated
				coverage["unknown"] += b.Unknown
				coverage["boundary"] += b.BoundaryExcluded
			}
		}
	}
	for _, quality := range []string{"valid", "first", "gap", "reset", "repeat", "unknown", "boundary"} {
		if coverage[quality] == 0 {
			t.Fatalf("parity fixture omitted %s classification", quality)
		}
	}
	t.Log("bounded traffic matches immutable view across 2 sources and 9 windows, all interval-quality categories, reverse arrival and exact predecessor boundaries")
}
