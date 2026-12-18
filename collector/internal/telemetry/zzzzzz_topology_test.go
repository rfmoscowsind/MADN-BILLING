package telemetry

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/jackc/pgx/v5"
)

func topologyTestTime(at time.Time) *time.Time { return &at }

func TestNOCTopologyProtocolBoundaries(t *testing.T) {
	asOf := normalizedTime(time.Now()).Add(-time.Second)
	request := NOCBridgeRequest{Operation: "topology", OrganizationID: 9188, Source: "radius", AsOf: &asOf}
	for i := 1; i <= MaxNOCTopologyBindings; i++ {
		request.Bindings = append(request.Bindings, NOCTopologyBindingRequest{
			Ref: fmt.Sprintf("00000000-0000-4000-8000-%012x", i), NASID: "00000000-0000-4000-8000-000000009188",
			Username: fmt.Sprintf("synthetic-topology-%03d", i), OwnershipStart: asOf.Add(-time.Hour), EvidenceStart: asOf.Add(-time.Minute),
		})
	}
	encode := func(input any) []byte {
		t.Helper()
		body, err := json.Marshal(input)
		check(t, err)
		return body
	}
	body := encode(request)
	if len(body) <= MaxNOCRequestBytes || len(body) > MaxNOCTopologyRequestBytes {
		t.Fatal("maximum valid topology request must exercise its operation-specific cap")
	}
	decoded, err := DecodeNOCBridgeRequest(bytes.NewReader(body))
	check(t, err)
	if len(decoded.Bindings) != MaxNOCTopologyBindings {
		t.Fatal("valid maximum topology request lost a binding")
	}
	base := request
	base.Bindings = append([]NOCTopologyBindingRequest{}, request.Bindings[:2]...)
	for name, change := range map[string]func(*NOCBridgeRequest){
		"empty":              func(r *NOCBridgeRequest) { r.Bindings = nil },
		"too many":           func(r *NOCBridgeRequest) { r.Bindings = append(request.Bindings, request.Bindings[0]) },
		"duplicate ref":      func(r *NOCBridgeRequest) { r.Bindings[1].Ref = r.Bindings[0].Ref },
		"duplicate identity": func(r *NOCBridgeRequest) { r.Bindings[1].Username = r.Bindings[0].Username },
		"bad scope":          func(r *NOCBridgeRequest) { r.OrganizationID = 0 },
		"combined source":    func(r *NOCBridgeRequest) { r.Source = "radius,routeros" },
		"nas input":          func(r *NOCBridgeRequest) { r.NASID = r.Bindings[0].NASID },
		"username input":     func(r *NOCBridgeRequest) { r.Username = "untrusted" },
		"caller window":      func(r *NOCBridgeRequest) { r.From = &asOf },
		"missing clock":      func(r *NOCBridgeRequest) { r.AsOf = nil },
		"future clock":       func(r *NOCBridgeRequest) { r.AsOf = topologyTestTime(asOf.Add(time.Minute)) },
		"nanosecond clock":   func(r *NOCBridgeRequest) { r.AsOf = topologyTestTime(asOf.Add(time.Nanosecond)) },
		"old ownership":      func(r *NOCBridgeRequest) { r.Bindings[0].OwnershipStart = time.Date(1999, 1, 1, 0, 0, 0, 0, time.UTC) },
		"reversed boundary":  func(r *NOCBridgeRequest) { r.Bindings[0].OwnershipStart = asOf },
		"future boundary":    func(r *NOCBridgeRequest) { r.Bindings[0].EvidenceStart = asOf.Add(time.Microsecond) },
		"nanosecond boundary": func(r *NOCBridgeRequest) {
			r.Bindings[0].EvidenceStart = r.Bindings[0].EvidenceStart.Add(time.Nanosecond)
		},
		"raw private field":  func(r *NOCBridgeRequest) { r.Bindings[0].Username = "invalid\nidentity" },
		"oversized identity": func(r *NOCBridgeRequest) { r.Bindings[0].Username = strings.Repeat("x", 65) },
	} {
		t.Run(name, func(t *testing.T) {
			candidate := base
			candidate.Bindings = append([]NOCTopologyBindingRequest{}, base.Bindings...)
			change(&candidate)
			if _, err := DecodeNOCBridgeRequest(bytes.NewReader(encode(candidate))); err == nil {
				t.Fatal("invalid topology protocol accepted")
			}
		})
	}
	valid := string(encode(base))
	for _, invalid := range []string{
		valid + " {}", strings.Repeat(" ", MaxNOCTopologyRequestBytes) + valid,
		strings.TrimSuffix(valid, "}") + `,"nas_id":""}`,
		strings.TrimSuffix(valid, "}") + `,"cursor":null}`,
		strings.Replace(valid, `"username":`, `"secret":"synthetic","username":`, 1),
		strings.Repeat(" ", MaxNOCRequestBytes) + `{"operation":"health","organization_id":9188,"source":"radius","nas_id":"00000000-0000-4000-8000-000000009188"}`,
		`{"operation":"health","organization_id":9188,"source":"radius","nas_id":"00000000-0000-4000-8000-000000009188","bindings":null}`,
	} {
		if _, err := DecodeNOCBridgeRequest(strings.NewReader(invalid)); err == nil {
			t.Fatal("unexpected fields, trailing data or operation byte limit accepted")
		}
	}
}

func TestNOCTopologyEvidenceWinnerAndFreshness(t *testing.T) {
	asOf := time.Date(2026, 12, 18, 0, 30, 0, 123456000, time.UTC)
	freshness, count := int64(90000), 1
	target := NOCTopologyTarget{Ref: "00000000-0000-4000-8000-000000000001", NASID: "00000000-0000-4000-8000-000000009188",
		SubscriberKey: strings.Repeat("a", 64), OwnershipStart: asOf.Add(-2 * time.Hour), EvidenceStart: asOf.Add(-30 * time.Minute)}
	base := topologySourceRow{Ref: target.Ref, NASID: target.NASID, PollObserved: topologyTestTime(asOf.Add(-time.Second)),
		PollReceived: topologyTestTime(asOf.Add(-time.Second)), PollState: "complete", FreshnessMS: &freshness, ReportedRows: &count}
	sample := func(row *topologySourceRow, age time.Duration) {
		row.SampleCount = 1
		row.SampleAt = topologyTestTime(asOf.Add(-age))
	}
	stop := func(row *topologySourceRow, age time.Duration) {
		key, cause := strings.Repeat("b", 64), "lost-carrier"
		row.StopRecord, row.StopCause, row.StopVersions = &key, &cause, 1
		row.StopStarted, row.StopAt = topologyTestTime(asOf.Add(-time.Hour)), topologyTestTime(asOf.Add(-age))
		row.StopReceived = topologyTestTime(asOf.Add(-age).Add(time.Microsecond))
	}
	tests := []struct {
		name, source, signal, reason string
		change                       func(*topologySourceRow)
	}{
		{"complete empty", "radius", "unknown", "missing_session_evidence", func(*topologySourceRow) {}},
		{"missing poll", "radius", "unknown", "missing_poll", func(r *topologySourceRow) {
			r.PollState = "missing"
			r.PollObserved = nil
			r.PollReceived = nil
			r.FreshnessMS = nil
			r.ReportedRows = nil
		}},
		{"partial newer poll", "radius", "unknown", "incomplete_poll", func(r *topologySourceRow) {
			stop(r, 20*time.Second)
			r.PollState = "partial"
			r.PollReason = "incomplete"
		}},
		{"error newer poll", "radius", "unknown", "error_poll", func(r *topologySourceRow) { stop(r, 20*time.Second); r.PollState = "error"; r.PollReason = "timeout" }},
		{"stale poll", "radius", "unknown", "stale_poll", func(r *topologySourceRow) {
			stop(r, 20*time.Second)
			r.PollObserved = topologyTestTime(asOf.Add(-90*time.Second - time.Microsecond))
		}},
		{"future poll", "radius", "unknown", "invalid_poll", func(r *topologySourceRow) {
			stop(r, 20*time.Second)
			r.PollObserved = topologyTestTime(asOf.Add(time.Microsecond))
		}},
		{"received before observation", "radius", "unknown", "invalid_poll", func(r *topologySourceRow) { r.PollReceived = topologyTestTime(asOf.Add(-2 * time.Second)) }},
		{"fresh sample", "radius", "session_observed", "session_observed", func(r *topologySourceRow) { sample(r, 20*time.Second) }},
		{"fresh RouterOS presence", "routeros", "session_observed", "session_observed", func(r *topologySourceRow) { sample(r, time.Second) }},
		{"no RouterOS Stop capability", "routeros", "unknown", "missing_session_evidence", func(r *topologySourceRow) { stop(r, 20*time.Second) }},
		{"source freshness exact", "radius", "session_observed", "session_observed", func(r *topologySourceRow) { sample(r, 90*time.Second) }},
		{"source freshness microsecond outside", "radius", "unknown", "stale_session_evidence", func(r *topologySourceRow) { sample(r, 90*time.Second+time.Microsecond) }},
		{"replayed old sample", "radius", "unknown", "stale_session_evidence", func(r *topologySourceRow) { sample(r, 2*time.Minute) }},
		{"unknown source timestamp suppresses old Stop", "radius", "unknown", "invalid_session_evidence", func(r *topologySourceRow) { stop(r, 20*time.Second); r.SampleCount = 1; r.SampleInvalid = true }},
		{"preownership source sample", "radius", "unknown", "pre_identity_evidence", func(r *topologySourceRow) { sample(r, 20*time.Second); r.SamplePreIdentity = true }},
		{"reported Stop", "radius", "session_end_reported", "session_end_reported", func(r *topologySourceRow) { stop(r, 20*time.Second) }},
		{"later distinct session supersedes Stop", "radius", "session_observed", "session_observed", func(r *topologySourceRow) { stop(r, 20*time.Second); sample(r, 10*time.Second) }},
		{"earlier other open session counterevidence", "radius", "unknown", "conflicting_session_evidence", func(r *topologySourceRow) {
			stop(r, 20*time.Second)
			sample(r, 30*time.Second)
			r.OtherOpenSession = true
		}},
		{"later distinct sample despite earlier other session", "radius", "session_observed", "session_observed", func(r *topologySourceRow) {
			stop(r, 20*time.Second)
			sample(r, 10*time.Second)
			r.OtherOpenSession = true
		}},
		{"same session after its Stop", "radius", "unknown", "conflicting_session_evidence", func(r *topologySourceRow) {
			stop(r, 20*time.Second)
			sample(r, 10*time.Second)
			r.SameClosedSession = true
		}},
		{"timestamp tie", "radius", "unknown", "conflicting_session_evidence", func(r *topologySourceRow) { stop(r, 20*time.Second); sample(r, 20*time.Second) }},
		{"latest conflict", "radius", "unknown", "conflicting_session_evidence", func(r *topologySourceRow) { stop(r, 20*time.Second); r.StopVersions = 2 }},
		{"distinct latest records tie", "radius", "unknown", "conflicting_session_evidence", func(r *topologySourceRow) { stop(r, 20*time.Second); r.StopTiedRecords = true }},
		{"latest foreign owner correction", "radius", "unknown", "conflicting_session_evidence", func(r *topologySourceRow) { stop(r, 20*time.Second); r.StopOtherIdentity = true }},
		{"old ownership Stop", "radius", "unknown", "pre_identity_evidence", func(r *topologySourceRow) {
			stop(r, 20*time.Second)
			r.StopStarted = topologyTestTime(target.OwnershipStart.Add(-time.Microsecond))
		}},
		{"future Stop", "radius", "unknown", "invalid_session_evidence", func(r *topologySourceRow) { stop(r, -time.Microsecond); r.StopReceived = topologyTestTime(asOf) }},
		{"Stop TTL exact", "radius", "session_end_reported", "session_end_reported", func(r *topologySourceRow) { stop(r, 900*time.Second) }},
		{"Stop TTL microsecond outside", "radius", "unknown", "stale_session_evidence", func(r *topologySourceRow) { stop(r, 900*time.Second+time.Microsecond) }},
		{"later sample supersedes older conflicted record", "radius", "session_observed", "session_observed", func(r *topologySourceRow) {
			stop(r, 20*time.Second)
			sample(r, 10*time.Second)
			r.StopVersions = 2
		}},
		{"later sample supersedes older tied records", "radius", "session_observed", "session_observed", func(r *topologySourceRow) {
			stop(r, 20*time.Second)
			sample(r, 10*time.Second)
			r.StopTiedRecords = true
		}},
	}
	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			row := base
			test.change(&row)
			_, item := topologyEvidence(9188, test.source, target, row, asOf)
			if item.Signal != test.signal || item.Reason != test.reason {
				t.Fatalf("signal=%s reason=%s; want %s/%s", item.Signal, item.Reason, test.signal, test.reason)
			}
			if item.Signal == "unknown" && (item.EvidenceID != nil || item.TerminateCause != nil) {
				t.Fatal("unknown evidence exposed a selected record or termination cause")
			}
			if item.Signal != "unknown" && (item.EvidenceID == nil || !opaqueSubscriber.MatchString(*item.EvidenceID) || item.Freshness != "fresh") {
				t.Fatal("positive evidence lacks a bounded opaque reference or freshness")
			}
			if item.Reason == "pre_identity_evidence" && (item.ObservedAt != nil || item.ReceivedAt != nil) {
				t.Fatal("previous ownership timestamps exposed")
			}
		})
	}
}

func TestNOCTopologyBatchPostgresIntegration(t *testing.T) {
	readDSN, adminDSN := os.Getenv("MADN_NOC_TEST_READER_DSN"), os.Getenv("MADN_NOC_TEST_ADMIN_DSN")
	if readDSN == "" || adminDSN == "" {
		t.Skip("isolated NOC topology database not configured")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 60*time.Second)
	defer cancel()
	cfg, err := pgx.ParseConfig(adminDSN)
	check(t, err)
	if cfg.Database != "madn_telemetry_test" {
		t.Fatal("refusing non-test topology telemetry database")
	}
	admin, err := pgx.ConnectConfig(ctx, cfg)
	check(t, err)
	defer admin.Close(ctx)
	var existing int
	check(t, admin.QueryRow(ctx, `SELECT
		(SELECT count(*) FROM telemetry.polls WHERE organization_id IN (9188,9189))+
		(SELECT count(*) FROM telemetry.closed_session_evidence WHERE organization_id IN (9188,9189))`).Scan(&existing))
	if existing != 0 {
		t.Fatal("synthetic topology fixture organizations must start empty")
	}
	defer func() {
		cleanup, done := context.WithTimeout(context.Background(), 5*time.Second)
		defer done()
		for _, table := range []string{"session_samples", "polls", "closed_session_evidence"} {
			_, err := admin.Exec(cleanup, "DELETE FROM telemetry."+table+" WHERE organization_id IN (9188,9189)")
			if err != nil {
				t.Error("synthetic topology cleanup failed")
			}
		}
	}()
	reader, err := OpenNOC(ctx, readDSN)
	check(t, err)
	var readOnly string
	check(t, reader.pool.QueryRow(ctx, "SHOW transaction_read_only").Scan(&readOnly))
	reader.Close()
	if readOnly != "on" {
		t.Fatal("topology reader did not retain read-only transaction default")
	}
	asOf := normalizedTime(time.Now()).Add(-5 * time.Second)
	nas1, nas2, unrelatedNAS := "00000000-0000-4000-8000-000000009188", "00000000-0000-4000-8000-000000009189", "00000000-0000-4000-8000-000000009190"
	key := bytes.Repeat([]byte{43}, 32) // synthetic, never a deployed identity key
	encodedKey := base64.StdEncoding.EncodeToString(key)
	request := NOCBridgeRequest{Operation: "topology", OrganizationID: 9188, Source: "radius", AsOf: &asOf}
	for i := 0; i < MaxNOCTopologyBindings; i++ {
		nas := nas1
		if i >= 128 {
			nas = nas2
		}
		request.Bindings = append(request.Bindings, NOCTopologyBindingRequest{
			Ref: fmt.Sprintf("00000000-0000-4000-8000-%012x", i+1), NASID: nas,
			Username:       fmt.Sprintf("synthetic-session-%03d", i%128),
			OwnershipStart: asOf.Add(-2 * time.Hour), EvidenceStart: asOf.Add(-5 * time.Minute),
		})
	}
	subscriber := func(index int, source string) string {
		b := request.Bindings[index]
		return opaque(key, Stream{OrganizationID: 9188, NASID: b.NASID, Source: source}, "subscriber", b.Username)
	}
	session := func(index int) string { return fmt.Sprintf("%064x", index+1) }
	batch := &pgx.Batch{}
	addPoll := func(org int64, nas, source string, at, received time.Time, state, reason string, count int) {
		batch.Queue(`INSERT INTO telemetry.polls
			(organization_id,nas_id,source,observed_at,received_at,state,reason,freshness_ms,max_gap_ms,payload_sha256,session_count)
			VALUES ($1,$2,$3,$4,$5,$6,$7,90000,90000,$8,$9)`,
			org, nas, source, at, received, state, reason, strings.Repeat("a", 64), count)
	}
	addSample := func(org int64, nas, source string, poll time.Time, subscriber, session string, sampled, started *time.Time) {
		batch.Queue(`INSERT INTO telemetry.session_samples
			(organization_id,nas_id,source,observed_at,session_key,subscriber_key,sampled_at,started_at)
			VALUES ($1,$2,$3,$4,$5,$6,$7,$8)`, org, nas, source, poll, session, subscriber, sampled, started)
	}
	flush := func() {
		t.Helper()
		results := admin.SendBatch(ctx, batch)
		check(t, results.Close())
		batch = &pgx.Batch{}
	}
	poll1 := asOf.Add(-10 * time.Second)
	for _, nas := range []string{nas1, nas2} {
		addPoll(9188, nas, "radius", poll1, poll1.Add(time.Second), "complete", "", 128)
	}
	for i, binding := range request.Bindings {
		// The session starts after ownership but before the diagram was drawn.
		// Only its source sample, not its start, must follow evidence_start.
		addSample(9188, binding.NASID, "radius", poll1, subscriber(i, "radius"), session(i),
			topologyTestTime(asOf.Add(-20*time.Second)), topologyTestTime(asOf.Add(-time.Hour)))
	}
	flush()
	run := func(input NOCBridgeRequest) NOCTopologyResponse {
		t.Helper()
		body, err := json.Marshal(input)
		check(t, err)
		var output bytes.Buffer
		check(t, RunNOCBridge(ctx, bytes.NewReader(body), &output, readDSN, encodedKey))
		if output.Len() >= MaxNOCResponseBytes || strings.Contains(output.String(), "synthetic-session-") ||
			strings.Contains(output.String(), "subscriber_key") || strings.Contains(output.String(), encodedKey) ||
			strings.Contains(output.String(), subscriber(0, "radius")) {
			t.Fatal("topology bridge leaked a private identity or exceeded its output bound")
		}
		var envelope struct {
			Data NOCTopologyResponse `json:"data"`
		}
		check(t, json.Unmarshal(output.Bytes(), &envelope))
		if !envelope.Data.AsOf.Equal(*input.AsOf) || len(envelope.Data.Items) != len(input.Bindings) {
			t.Fatal("batch lost its common clock or complete binding coverage")
		}
		return envelope.Data
	}
	first := run(request)
	if len(first.Polls) != 2 || first.Polls[0].NASID != nas1 || first.Polls[1].NASID != nas2 {
		t.Fatal("256-binding batch lost exact NAS scope")
	}
	for _, item := range first.Items {
		if item.Signal != "session_observed" || item.Freshness != "fresh" {
			t.Fatalf("valid long-running owned session did not produce current sample evidence: %s", item.Reason)
		}
	}
	// A later poll replaces the old presence snapshot, including explicit empty
	// subscriber results. The other NAS receives a future source timestamp.
	poll2 := asOf.Add(-time.Second)
	addPoll(9188, nas1, "radius", poll2, poll2, "complete", "", 10)
	addPoll(9188, nas2, "radius", asOf.Add(time.Microsecond), asOf.Add(-time.Microsecond), "complete", "", 0)
	for _, i := range []int{1, 2, 3, 4, 5, 6, 7, 8, 12, 22} {
		at, started := topologyTestTime(asOf.Add(-10*time.Second)), topologyTestTime(asOf.Add(-time.Hour))
		switch i {
		case 2:
			at = topologyTestTime(asOf.Add(-40 * time.Second))
		case 3:
			at = topologyTestTime(asOf.Add(-20 * time.Second))
		case 5:
			at = topologyTestTime(asOf.Add(-90*time.Second - time.Microsecond))
		case 6:
			at = topologyTestTime(request.Bindings[i].EvidenceStart.Add(-time.Microsecond))
		case 7:
			started = topologyTestTime(request.Bindings[i].OwnershipStart.Add(-time.Microsecond))
		case 8:
			at = nil
		}
		addSample(9188, nas1, "radius", poll2, subscriber(i, "radius"), session(i), at, started)
	}
	// Identical opaque values under a different tenant or NAS remain unrelated.
	addPoll(9189, nas1, "radius", poll2, poll2, "complete", "", 1)
	addSample(9189, nas1, "radius", poll2, subscriber(20, "radius"), session(20), topologyTestTime(poll2), topologyTestTime(asOf.Add(-time.Hour)))
	addPoll(9188, unrelatedNAS, "radius", poll2, poll2, "complete", "", 1)
	addSample(9188, unrelatedNAS, "radius", poll2, subscriber(20, "radius"), session(20), topologyTestTime(poll2), topologyTestTime(asOf.Add(-time.Hour)))
	addStop := func(index, record, revision int, owner string, started, stopped, received time.Time, sessionKey string) {
		if owner == "" {
			owner = subscriber(index, "radius")
		}
		if sessionKey == "" {
			sessionKey = fmt.Sprintf("%064x", 500000+record)
		}
		batch.Queue(`INSERT INTO telemetry.closed_session_evidence
			(organization_id,nas_id,record_key,session_key,subscriber_key,evidence_sha256,started_at,stopped_at,received_at,terminate_cause)
			VALUES (9188,$1,$2,$3,$4,$5,$6,$7,$8,'lost-carrier')`,
			nas1, fmt.Sprintf("%064x", record), sessionKey, owner, fmt.Sprintf("%064x", record*100+revision), started, stopped, received)
	}
	started := asOf.Add(-time.Hour)
	for i := 0; i <= 4; i++ {
		key := ""
		if i == 4 {
			key = session(i)
		}
		addStop(i, 1000+i, 1, "", started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second), key)
	}
	otherOwner := opaque(key, Stream{OrganizationID: 9188, NASID: nas1, Source: "radius"}, "subscriber", "synthetic-other-owner")
	// A's other-owner correction is later than B. Choosing B before inspecting
	// all A versions would incorrectly resurrect a convenient clean Stop.
	addStop(9, 9001, 1, "", started, asOf.Add(-40*time.Second), asOf.Add(-39*time.Second), "")
	addStop(9, 9001, 2, otherOwner, started, asOf.Add(-5*time.Second), asOf.Add(-4*time.Second), "")
	addStop(9, 9002, 1, "", started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second), "")
	addStop(10, 10001, 1, "", started, asOf.Add(-30*time.Second), asOf.Add(-29*time.Second), "")
	addStop(10, 10002, 1, "", request.Bindings[10].OwnershipStart.Add(-time.Microsecond), asOf.Add(-10*time.Second), asOf.Add(-9*time.Second), "")
	addStop(11, 11001, 1, "", started, asOf.Add(-30*time.Second), asOf.Add(-29*time.Second), "")
	addStop(11, 11002, 1, "", started, asOf.Add(time.Microsecond), asOf.Add(-time.Microsecond), "")
	// Retained ordinary history must not permanently erase a fresh sample or
	// a latest clean Stop. These counts exceed the former lifetime row cap.
	const oldHistoryRows, recentHistoryRows = 4096, 512
	for i := 0; i < oldHistoryRows; i++ {
		stop := asOf.Add(-7*24*time.Hour + time.Duration(i)*time.Minute)
		addStop(12, 120000+i, 1, "", stop.Add(-30*time.Second), stop, stop.Add(time.Microsecond), "")
	}
	for version := 1; version <= 32; version++ {
		stop := asOf.Add(-30*time.Second + time.Duration(version)*time.Microsecond)
		addStop(13, 13000, version, "", started, stop, stop.Add(time.Microsecond), "")
	}
	for i := 0; i < recentHistoryRows; i++ {
		stop := asOf.Add(time.Duration(i-recentHistoryRows) * time.Minute)
		addStop(14, 140000+i, 1, "", stop.Add(-30*time.Second), stop, stop.Add(time.Microsecond), "")
	}
	// Many versions of an older record do not veto a newer clean record.
	// Conversely, even identical projected Stop fields with distinct evidence
	// hashes remain conflicting revisions when that record is the newest.
	for version := 1; version <= 64; version++ {
		stop := asOf.Add(-120*time.Second + time.Duration(version)*time.Microsecond)
		addStop(15, 15000, version, "", started, stop, stop.Add(time.Microsecond), "")
	}
	addStop(15, 15001, 1, "", started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second), "")
	for version := 1; version <= 16; version++ {
		addStop(17, 17000, version, "", started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second), "")
	}
	// An exact immutable replay keeps one version, even after many attempts.
	batch.Queue(`INSERT INTO telemetry.closed_session_evidence
		(organization_id,nas_id,record_key,session_key,subscriber_key,evidence_sha256,started_at,stopped_at,received_at,terminate_cause)
		SELECT 9188,$1,$2,$3,$4,$5,$6,$7,$8,'lost-carrier' FROM generate_series(1,64)
		ON CONFLICT (organization_id,nas_id,record_key,evidence_sha256) DO NOTHING`,
		nas1, fmt.Sprintf("%064x", 18000), fmt.Sprintf("%064x", 518000), subscriber(18, "radius"),
		fmt.Sprintf("%064x", 1800001), started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second))
	// A very old subscriber version can gain a recent other-owner correction.
	// Filtering record membership to the current freshness/ownership window
	// would hide this conflict and incorrectly return the newer clean Stop.
	oldStop := asOf.Add(-9 * 24 * time.Hour)
	addStop(19, 19000, 1, "", oldStop.Add(-time.Hour), oldStop, oldStop.Add(time.Second), "")
	addStop(19, 19000, 2, otherOwner, oldStop.Add(-time.Hour), asOf.Add(-5*time.Second), asOf.Add(-4*time.Second), "")
	for i := 0; i < 200; i++ {
		stop := asOf.Add(-400*time.Second + time.Duration(i)*time.Second)
		addStop(19, 190000+i, 1, "", started, stop, stop.Add(time.Microsecond), "")
	}
	addStop(19, 19001, 1, "", started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second), "")
	// A clean key sorting first must not hide a conflicting record tied at the
	// newest Stop time. A later distinct session still supersedes it.
	for _, index := range []int{21, 22} {
		addStop(index, index*1000+1, 1, "", started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second), "")
		addStop(index, index*1000+2, 1, "", started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second), "")
		addStop(index, index*1000+2, 2, otherOwner, started, asOf.Add(-20*time.Second), asOf.Add(-18*time.Second), "")
	}
	// Expand requested owners only after counting the record's full versions:
	// both requested bindings receive one conflict, never a clean split record.
	addStop(23, 23000, 1, "", started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second), "")
	addStop(23, 23000, 2, subscriber(24, "radius"), started, asOf.Add(-10*time.Second), asOf.Add(-9*time.Second), "")
	// A future receipt cannot establish requested ownership retroactively.
	addStop(25, 25000, 1, otherOwner, started, asOf.Add(-30*time.Second), asOf.Add(-29*time.Second), "")
	addStop(25, 25000, 2, "", started, asOf.Add(-10*time.Second), asOf.Add(time.Microsecond), "")
	addStop(16, 16001, 1, "", started, asOf.Add(-40*time.Second), asOf.Add(-39*time.Second), "")
	addStop(16, 16001, 2, otherOwner, started, asOf.Add(-5*time.Second), asOf.Add(time.Microsecond), "")
	addStop(16, 16002, 1, "", started, asOf.Add(-20*time.Second), asOf.Add(-19*time.Second), "")
	flush()
	index := func(data NOCTopologyResponse) map[string]NOCTopologyItem {
		out := map[string]NOCTopologyItem{}
		for _, item := range data.Items {
			out[item.Ref] = item
		}
		return out
	}
	// Optional diagnostics use only this guarded synthetic database and the
	// reader's normal timeouts. Save the estimated plan before execution so a
	// timeout still leaves a useful artifact. No production adapter hook exists.
	explain := func(analyze bool) {
		t.Helper()
		path := os.Getenv("MADN_NOC_TEST_EXPLAIN_PATH")
		if path == "" {
			return
		}
		if !filepath.IsAbs(path) {
			t.Fatal("synthetic query plan path must be absolute")
		}
		targets := make([]NOCTopologyTarget, 0, len(request.Bindings))
		for i, binding := range request.Bindings {
			targets = append(targets, NOCTopologyTarget{Ref: binding.Ref, NASID: binding.NASID,
				SubscriberKey: subscriber(i, request.Source), OwnershipStart: binding.OwnershipStart, EvidenceStart: binding.EvidenceStart})
		}
		encoded, err := json.Marshal(targets)
		check(t, err)
		reader, err := OpenNOC(ctx, readDSN)
		check(t, err)
		defer reader.Close()
		options := "EXPLAIN (FORMAT JSON) "
		if analyze {
			options = "EXPLAIN (ANALYZE,BUFFERS,FORMAT JSON) "
			path += ".analyzed.json"
		}
		var plan string
		check(t, reader.pool.QueryRow(ctx, options+nocTopologySQL, request.OrganizationID, request.Source, *request.AsOf, string(encoded)).Scan(&plan))
		file, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0600)
		check(t, err)
		_, err = file.WriteString(plan)
		closeErr := file.Close()
		check(t, err)
		check(t, closeErr)
		t.Logf("saved synthetic topology query plan: %s", path)
	}
	explain(false)
	measuredStart := time.Now()
	second := run(request)
	t.Logf("one synthetic exact-history batch: %d bindings, %d old records and %d recent records for two busy subscribers, elapsed %s (not a capacity benchmark)",
		len(request.Bindings), oldHistoryRows, recentHistoryRows, time.Since(measuredStart))
	explain(true)
	items := index(second)
	for i, want := range map[int][2]string{
		0: {"session_end_reported", "session_end_reported"}, 1: {"session_observed", "session_observed"},
		2: {"unknown", "conflicting_session_evidence"}, 3: {"unknown", "conflicting_session_evidence"},
		4: {"unknown", "conflicting_session_evidence"}, 5: {"unknown", "stale_session_evidence"},
		6: {"unknown", "pre_identity_evidence"}, 7: {"unknown", "pre_identity_evidence"},
		8: {"unknown", "invalid_session_evidence"}, 9: {"unknown", "conflicting_session_evidence"},
		10: {"unknown", "pre_identity_evidence"}, 11: {"unknown", "invalid_session_evidence"},
		12: {"session_observed", "session_observed"}, 13: {"unknown", "conflicting_session_evidence"},
		14: {"session_end_reported", "session_end_reported"}, 15: {"session_end_reported", "session_end_reported"},
		16: {"session_end_reported", "session_end_reported"}, 17: {"unknown", "conflicting_session_evidence"},
		18: {"session_end_reported", "session_end_reported"}, 19: {"unknown", "conflicting_session_evidence"},
		20: {"unknown", "missing_session_evidence"},
		21: {"unknown", "conflicting_session_evidence"}, 22: {"session_observed", "session_observed"},
		23: {"unknown", "conflicting_session_evidence"}, 24: {"unknown", "conflicting_session_evidence"},
		25:  {"unknown", "missing_session_evidence"},
		128: {"unknown", "invalid_poll"},
	} {
		item := items[request.Bindings[i].Ref]
		if item.Signal != want[0] || item.Reason != want[1] {
			t.Fatalf("fixture %d: got %s/%s, want %s/%s", i, item.Signal, item.Reason, want[0], want[1])
		}
	}
	if len(second.Polls) != 2 {
		t.Fatal("unrequested tenant or NAS appeared in result")
	}
	later := request
	later.AsOf = topologyTestTime(asOf.Add(2 * time.Microsecond))
	laterItems := index(run(later))
	corrected := laterItems[request.Bindings[16].Ref]
	if corrected.Signal != "unknown" || corrected.Reason != "conflicting_session_evidence" {
		t.Fatal("late correction did not become conflicting after the frozen received cutoff")
	}
	if item := laterItems[request.Bindings[25].Ref]; item.Signal != "unknown" || item.Reason != "conflicting_session_evidence" {
		t.Fatal("late requested-owner receipt did not establish conflicting record membership")
	}
	rebound := request
	rebound.Bindings = append([]NOCTopologyBindingRequest{}, request.Bindings[1:2]...)
	rebound.Bindings[0].Ref = "00000000-0000-4000-8000-000000999999"
	rebound.Bindings[0].OwnershipStart, rebound.Bindings[0].EvidenceStart = asOf.Add(-5*time.Second), asOf.Add(-5*time.Second)
	if item := run(rebound).Items[0]; item.Signal != "unknown" || item.Reason != "pre_identity_evidence" || item.ObservedAt != nil {
		t.Fatal("same username with a new binding reused preownership evidence")
	}
	addPoll(9188, nas1, "routeros", poll2, poll2, "complete", "", 1)
	addSample(9188, nas1, "routeros", poll2, subscriber(1, "routeros"), session(1), nil, nil)
	flush()
	router := request
	router.Source = "routeros"
	routerData := run(router)
	if item := index(routerData)[request.Bindings[1].Ref]; item.Signal != "session_observed" {
		t.Fatal("RouterOS current presence incorrectly required an unavailable session start")
	}
	for _, item := range routerData.Items {
		if item.Signal == "session_end_reported" {
			t.Fatal("RADIUS Stop evidence crossed into RouterOS")
		}
	}
	// Receipt after the response clock cannot enter this snapshot. Once it can,
	// the newer failed poll suppresses all earlier convenient positive evidence.
	addPoll(9188, nas1, "radius", asOf.Add(-500*time.Millisecond), asOf.Add(3*time.Microsecond), "error", "unavailable", 0)
	flush()
	if item := index(run(request))[request.Bindings[0].Ref]; item.Signal != "session_end_reported" {
		t.Fatal("later receipt changed a frozen topology snapshot")
	}
	later.AsOf = topologyTestTime(asOf.Add(4 * time.Microsecond))
	if item := index(run(later))[request.Bindings[0].Ref]; item.Signal != "unknown" || item.Reason != "error_poll" {
		t.Fatal("latest failed poll resurrected a prior reported end")
	}
}
