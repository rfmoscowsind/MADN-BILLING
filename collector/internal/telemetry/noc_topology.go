package telemetry

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"sort"
	"time"

	"github.com/jackc/pgx/v5"
)

const MaxNOCTopologyBindings = 256
const NOCTopologyFreshness = 900 * time.Second

// The private caller obtains every field from confirmed, scoped core records.
// No browser-supplied username, HMAC, timestamp or executable is accepted.
type NOCTopologyBindingRequest struct {
	Ref            string    `json:"ref"`
	NASID          string    `json:"nas_id"`
	Username       string    `json:"username"`
	OwnershipStart time.Time `json:"ownership_start"`
	EvidenceStart  time.Time `json:"evidence_start"`
}

// Library inputs contain collector HMAC keys, never raw source identities.
type NOCTopologyTarget struct {
	Ref            string    `json:"ref"`
	NASID          string    `json:"nas_id"`
	SubscriberKey  string    `json:"subscriber_key"`
	OwnershipStart time.Time `json:"ownership_start"`
	EvidenceStart  time.Time `json:"evidence_start"`
}

func (r NOCBridgeRequest) validateTopology() error {
	if r.OrganizationID <= 0 || (r.Source != "radius" && r.Source != "routeros") || r.AsOf == nil ||
		r.AsOf.Year() < 2000 || r.AsOf.After(time.Now().Add(5*time.Second)) || !normalizedTime(*r.AsOf).Equal(*r.AsOf) ||
		r.NASID != "" || r.Username != "" || r.OwnershipStart != nil || r.From != nil || r.Until != nil || r.Cursor != nil || r.Limit != 0 ||
		len(r.Bindings) == 0 || len(r.Bindings) > MaxNOCTopologyBindings {
		return ErrNOCScope
	}
	refs, identities := map[string]bool{}, map[string]bool{}
	for _, binding := range r.Bindings {
		identity := binding.NASID + "\x00" + binding.Username
		if !uuidPattern.MatchString(binding.Ref) || !uuidPattern.MatchString(binding.NASID) ||
			!validIdentity(binding.Username) || len(binding.Username) > 64 || refs[binding.Ref] || identities[identity] ||
			!topologyTimesValid(binding.OwnershipStart, binding.EvidenceStart, *r.AsOf) {
			return ErrNOCScope
		}
		refs[binding.Ref], identities[identity] = true, true
	}
	return nil
}

func topologyTimesValid(ownership, evidence, asOf time.Time) bool {
	return ownership.Year() >= 2000 && !ownership.After(evidence) && !evidence.After(asOf) &&
		normalizedTime(ownership).Equal(ownership) && normalizedTime(evidence).Equal(evidence)
}

type NOCTopologyPoll struct {
	NASID string `json:"nas_id"`
	NOCPollHealth
}

type NOCTopologyItem struct {
	Ref            string     `json:"ref"`
	Signal         string     `json:"signal"`
	Quality        string     `json:"quality"`
	Reason         string     `json:"reason"`
	Freshness      string     `json:"freshness"`
	ObservedAt     *time.Time `json:"observed_at"`
	ReceivedAt     *time.Time `json:"received_at"`
	EvidenceID     *string    `json:"evidence_id"`
	TerminateCause *string    `json:"terminate_cause"`
}

type NOCTopologyResponse struct {
	AsOf  time.Time         `json:"as_of"`
	Polls []NOCTopologyPoll `json:"polls"`
	Items []NOCTopologyItem `json:"items"`
}

type topologySourceRow struct {
	Ref, NASID                        string
	PollObserved, PollReceived        *time.Time
	PollState, PollReason             string
	FreshnessMS                       *int64
	ReportedRows                      *int
	SampleCount                       int64
	SampleAt                          *time.Time
	SampleInvalid, SamplePreIdentity  bool
	StopRecord                        *string
	StopVersions                      int64
	StopStarted, StopAt, StopReceived *time.Time
	StopOtherIdentity                 bool
	StopTiedRecords                   bool
	StopCause                         *string
	SameClosedSession                 bool
	OtherOpenSession                  bool
}

const nocTopologySQL = `
	WITH requested AS MATERIALIZED (
		SELECT * FROM jsonb_to_recordset($4::jsonb)
		AS r(ref text, nas_id uuid, subscriber_key text, ownership_start timestamptz, evidence_start timestamptz)
	), scopes AS (
		SELECT DISTINCT nas_id FROM requested
	), latest_polls AS MATERIALIZED (
		SELECT scope.nas_id, p.observed_at, p.received_at, p.state, p.reason, p.freshness_ms, p.session_count
		FROM scopes scope LEFT JOIN LATERAL (
			SELECT observed_at, received_at, state, reason, freshness_ms, session_count
			FROM telemetry.polls
			WHERE organization_id=$1 AND nas_id=scope.nas_id AND source=$2 AND received_at<=$3
			ORDER BY observed_at DESC LIMIT 1
		) p ON true
	), history_scope AS MATERIALIZED (
		SELECT array_agg(DISTINCT nas_id) AS nas_ids,
			jsonb_object_agg(nas_id::text||':'||subscriber_key,ref) AS ref_by_identity
		FROM requested
	), scoped_history AS MATERIALIZED (
		SELECT e.nas_id,e.record_key,e.started_at,e.stopped_at,e.received_at,
			e.subscriber_key,e.terminate_cause,e.session_key,
			scope.ref_by_identity->>(e.nas_id::text||':'||e.subscriber_key) AS requested_ref
		FROM history_scope scope CROSS JOIN telemetry.closed_session_evidence e
		WHERE $2='radius' AND e.organization_id=$1 AND e.nas_id=ANY(scope.nas_ids) AND e.received_at<=$3
	), record_heads AS MATERIALIZED (
		SELECT e.nas_id,e.record_key,count(*)::bigint AS versions,
			min(e.started_at) AS started_at,max(e.stopped_at) AS stopped_at,max(e.received_at) AS received_at,
			CASE WHEN count(*)=1 THEN min(e.subscriber_key) END AS subscriber_key,
			CASE WHEN count(*)=1 THEN min(e.terminate_cause) END AS cause,
			CASE WHEN count(*)=1 THEN min(e.session_key) END AS session_key,
			array_agg(DISTINCT e.requested_ref) FILTER (WHERE e.requested_ref IS NOT NULL) AS refs
		FROM scoped_history e
		GROUP BY e.nas_id,e.record_key
		HAVING count(e.requested_ref)>0
	), ranked_records AS (
		SELECT matched.ref,h.*,
			row_number() OVER (PARTITION BY matched.ref ORDER BY h.stopped_at DESC,h.record_key ASC) AS position,
			lead(h.stopped_at) OVER (PARTITION BY matched.ref ORDER BY h.stopped_at DESC,h.record_key ASC) AS next_stop
		FROM record_heads h CROSS JOIN LATERAL unnest(h.refs) matched(ref)
	), history AS MATERIALIZED (
		SELECT *,stopped_at=next_stop AS tied_records FROM ranked_records WHERE position=1
	)
	SELECT r.ref, r.nas_id::text,
		p.observed_at, p.received_at, coalesce(p.state,'missing'), coalesce(p.reason,''), p.freshness_ms, p.session_count,
		s.sample_count, s.counter_at, s.invalid_time, s.pre_identity,
		h.record_key, coalesce(h.versions,0), h.started_at, h.stopped_at, h.received_at,
		coalesce(h.subscriber_key<>r.subscriber_key,false), coalesce(h.tied_records,false), h.cause,
		EXISTS (
			SELECT 1 FROM telemetry.session_samples exact_session
			WHERE $2='radius' AND h.versions=1 AND exact_session.organization_id=$1
			  AND exact_session.nas_id=r.nas_id AND exact_session.source=$2
			  AND exact_session.subscriber_key=r.subscriber_key AND exact_session.observed_at=p.observed_at
			  AND exact_session.session_key=h.session_key AND exact_session.sampled_at>=h.stopped_at
		),
		EXISTS (
			SELECT 1 FROM telemetry.session_samples other_session
			WHERE $2='radius' AND h.versions=1 AND other_session.organization_id=$1
			  AND other_session.nas_id=r.nas_id AND other_session.source=$2
			  AND other_session.subscriber_key=r.subscriber_key AND other_session.observed_at=p.observed_at
			  AND other_session.session_key<>h.session_key AND other_session.sampled_at<=h.stopped_at
			  AND other_session.started_at>=r.ownership_start AND other_session.sampled_at>=r.evidence_start
			  AND other_session.sampled_at>=$3::timestamptz-LEAST(p.freshness_ms,900000)*interval '1 millisecond'
		)
	FROM requested r JOIN latest_polls p ON p.nas_id=r.nas_id
	LEFT JOIN history h ON h.ref=r.ref
	LEFT JOIN LATERAL (
		SELECT count(*)::bigint AS sample_count,
			max(CASE WHEN $2='radius' THEN sample.sampled_at ELSE coalesce(sample.sampled_at,sample.observed_at) END) AS counter_at,
			coalesce(bool_or(
				CASE WHEN $2='radius' THEN sample.sampled_at IS NULL OR sample.started_at IS NULL
					OR sample.sampled_at<sample.started_at ELSE false END
				OR sample.sampled_at>sample.observed_at),false) AS invalid_time,
			coalesce(bool_or((CASE WHEN $2='radius' THEN sample.sampled_at ELSE coalesce(sample.sampled_at,sample.observed_at) END)<r.evidence_start
				OR ($2='radius' AND sample.started_at<r.ownership_start)),false) AS pre_identity
		FROM telemetry.session_samples sample
		WHERE sample.organization_id=$1 AND sample.nas_id=r.nas_id AND sample.source=$2
		  AND sample.subscriber_key=r.subscriber_key AND sample.observed_at=p.observed_at
	) s ON true
	ORDER BY r.ref`

// Topology executes one set-based query for the entire bounded graph, under a
// read-only repeatable-read transaction and the bridge's global deadline.
// Latest evidence is chosen before ownership/quality filtering. There is no
// fallback to an earlier good row and no inference from absent sessions.
// Record membership includes all retained versions received by asOf: an old
// subscriber version can acquire a newer correction for a different identity.
// One NAS-scoped history scan uses a bounded identity dictionary, counts every
// version and then expands matched refs. No statistics-dependent record join
// can repeat that history scan once per retained record or requested binding.
// Materialize the projected reference before aggregation: a cold planner may
// sort the history rows, and must not carry the whole identity dictionary in
// each sorted row. All record versions still participate in conflict checks.
// History is never truncated; expensive reads fail under the query deadline.
func (q *NOCQuery) Topology(ctx context.Context, organization int64, source string, asOf time.Time, targets []NOCTopologyTarget) (NOCTopologyResponse, error) {
	if organization <= 0 || (source != "radius" && source != "routeros") || asOf.Year() < 2000 ||
		asOf.After(time.Now().Add(5*time.Second)) || !normalizedTime(asOf).Equal(asOf) ||
		len(targets) == 0 || len(targets) > MaxNOCTopologyBindings {
		return NOCTopologyResponse{}, ErrNOCScope
	}
	byRef, identities := map[string]NOCTopologyTarget{}, map[string]bool{}
	for _, target := range targets {
		identity := target.NASID + "\x00" + target.SubscriberKey
		_, duplicate := byRef[target.Ref]
		if !uuidPattern.MatchString(target.Ref) || !uuidPattern.MatchString(target.NASID) ||
			!opaqueSubscriber.MatchString(target.SubscriberKey) || duplicate || identities[identity] ||
			!topologyTimesValid(target.OwnershipStart, target.EvidenceStart, asOf) {
			return NOCTopologyResponse{}, ErrNOCScope
		}
		byRef[target.Ref], identities[identity] = target, true
	}
	encoded, err := json.Marshal(targets)
	if err != nil {
		return NOCTopologyResponse{}, ErrNOCScope
	}
	tx, err := q.pool.BeginTx(ctx, pgx.TxOptions{IsoLevel: pgx.RepeatableRead, AccessMode: pgx.ReadOnly})
	if err != nil {
		return NOCTopologyResponse{}, errors.New("NOC topology snapshot unavailable")
	}
	defer tx.Rollback(ctx)
	rows, err := tx.Query(ctx, nocTopologySQL, organization, source, asOf, string(encoded))
	if err != nil {
		return NOCTopologyResponse{}, errors.New("NOC topology query unavailable")
	}
	defer rows.Close()
	out := NOCTopologyResponse{AsOf: asOf.UTC(), Polls: []NOCTopologyPoll{}, Items: make([]NOCTopologyItem, 0, len(targets))}
	polls := map[string]NOCTopologyPoll{}
	seen := map[string]bool{}
	for rows.Next() {
		var row topologySourceRow
		if err = rows.Scan(&row.Ref, &row.NASID, &row.PollObserved, &row.PollReceived, &row.PollState, &row.PollReason,
			&row.FreshnessMS, &row.ReportedRows, &row.SampleCount, &row.SampleAt, &row.SampleInvalid, &row.SamplePreIdentity,
			&row.StopRecord, &row.StopVersions, &row.StopStarted, &row.StopAt, &row.StopReceived, &row.StopOtherIdentity, &row.StopTiedRecords, &row.StopCause,
			&row.SameClosedSession, &row.OtherOpenSession); err != nil {
			return NOCTopologyResponse{}, errors.New("NOC topology response invalid")
		}
		target, ok := byRef[row.Ref]
		if !ok || seen[row.Ref] || row.NASID != target.NASID {
			return NOCTopologyResponse{}, errors.New("NOC topology scope invalid")
		}
		seen[row.Ref] = true
		poll, item := topologyEvidence(organization, source, target, row, asOf)
		polls[row.NASID] = poll
		out.Items = append(out.Items, item)
	}
	if rows.Err() != nil || len(out.Items) != len(targets) {
		return NOCTopologyResponse{}, errors.New("NOC topology read incomplete")
	}
	rows.Close()
	if tx.Commit(ctx) != nil {
		return NOCTopologyResponse{}, errors.New("NOC topology snapshot incomplete")
	}
	for _, poll := range polls {
		out.Polls = append(out.Polls, poll)
	}
	sort.Slice(out.Polls, func(i, j int) bool { return out.Polls[i].NASID < out.Polls[j].NASID })
	return out, nil
}

func topologyEvidence(organization int64, source string, target NOCTopologyTarget, row topologySourceRow, asOf time.Time) (NOCTopologyPoll, NOCTopologyItem) {
	for _, stamp := range []**time.Time{&row.PollObserved, &row.PollReceived, &row.SampleAt, &row.StopStarted, &row.StopAt, &row.StopReceived} {
		if *stamp != nil {
			utc := (**stamp).UTC()
			*stamp = &utc
		}
	}
	poll := NOCTopologyPoll{NASID: target.NASID, NOCPollHealth: NOCPollHealth{
		State: row.PollState, Reason: row.PollReason, Freshness: "missing", ObservationStatus: "unknown",
		ObservedAt: row.PollObserved, ReceivedAt: row.PollReceived, ReportedRows: row.ReportedRows,
	}}
	item := NOCTopologyItem{Ref: target.Ref, Signal: "unknown", Quality: "unknown", Reason: "missing_poll", Freshness: "missing"}
	if row.PollObserved == nil || row.PollReceived == nil || row.FreshnessMS == nil || row.PollState == "missing" {
		return poll, item
	}
	ttl := min(time.Duration(*row.FreshnessMS)*time.Millisecond, NOCTopologyFreshness)
	poll.Freshness = "stale"
	item.ObservedAt, item.ReceivedAt = row.PollObserved, row.PollReceived
	if row.PollObserved.After(asOf) || row.PollObserved.After(*row.PollReceived) || row.PollReceived.After(asOf) {
		item.Reason, item.Freshness = "invalid_poll", "invalid"
		return poll, item
	}
	if asOf.Sub(*row.PollObserved) > ttl {
		item.Reason, item.Freshness = "stale_poll", "stale"
		return poll, item
	}
	poll.Freshness = "fresh"
	item.Freshness = "fresh"
	if row.PollState != "complete" {
		item.Reason = "error_poll"
		if row.PollState == "partial" {
			item.Reason = "incomplete_poll"
		}
		return poll, item
	}
	poll.ObservationStatus = "observed"
	if row.PollObserved.Before(target.EvidenceStart) {
		return poll, topologyPreIdentity(item)
	}
	item.ObservedAt, item.ReceivedAt = nil, nil
	item.Reason, item.Freshness = "missing_session_evidence", "missing"
	var sampleRank *time.Time
	if row.SampleCount > 0 {
		sampleRank = row.SampleAt
		if row.SampleInvalid || sampleRank == nil {
			// An open record without a source timestamp was encountered in this
			// poll. It cannot make an earlier Stop look like current evidence.
			sampleRank = row.PollObserved
		}
	}
	stop := source == "radius" && row.StopRecord != nil && row.StopVersions > 0 && row.StopAt != nil
	if stop && sampleRank != nil && (row.StopAt.Equal(*sampleRank) || row.SameClosedSession || (row.OtherOpenSession && !sampleRank.After(*row.StopAt))) {
		return poll, topologyConflict(item)
	}
	if stop && (sampleRank == nil || row.StopAt.After(*sampleRank)) {
		if row.StopVersions != 1 || row.StopOtherIdentity || row.StopTiedRecords {
			return poll, topologyConflict(item)
		}
		if row.StopStarted == nil || row.StopStarted.Before(target.OwnershipStart) || row.StopAt.Before(target.EvidenceStart) {
			return poll, topologyPreIdentity(item)
		}
		item.ObservedAt, item.ReceivedAt = row.StopAt, row.StopReceived
		if row.StopReceived == nil || row.StopAt.After(asOf) || row.StopAt.After(*row.StopReceived) || row.StopAt.Before(*row.StopStarted) || row.StopCause == nil {
			item.Reason, item.Freshness = "invalid_session_evidence", "invalid"
			return poll, item
		}
		if asOf.Sub(*row.StopAt) > NOCTopologyFreshness {
			item.Reason, item.Freshness = "stale_session_evidence", "stale"
			return poll, item
		}
		item.Signal, item.Quality, item.Reason, item.Freshness = "session_end_reported", "reported", "session_end_reported", "fresh"
		item.TerminateCause = row.StopCause
		id := topologyEvidenceID(organization, source, target, "stop", *row.StopRecord, *row.StopAt)
		item.EvidenceID = &id
		return poll, item
	}
	if sampleRank == nil {
		return poll, item
	}
	if row.SamplePreIdentity {
		return poll, topologyPreIdentity(item)
	}
	item.ObservedAt, item.ReceivedAt = row.SampleAt, row.PollReceived
	if row.SampleInvalid || row.SampleAt == nil || row.SampleAt.After(asOf) || row.SampleAt.After(*row.PollObserved) || row.SampleAt.After(*row.PollReceived) {
		item.Reason, item.Freshness = "invalid_session_evidence", "invalid"
		return poll, item
	}
	if asOf.Sub(*row.SampleAt) > ttl {
		item.Reason, item.Freshness = "stale_session_evidence", "stale"
		return poll, item
	}
	item.Signal, item.Quality, item.Reason, item.Freshness = "session_observed", "observed", "session_observed", "fresh"
	id := topologyEvidenceID(organization, source, target, "sample", row.PollObserved.Format(time.RFC3339Nano), *row.SampleAt)
	item.EvidenceID = &id
	return poll, item
}

func topologyPreIdentity(item NOCTopologyItem) NOCTopologyItem {
	item.Reason, item.Freshness = "pre_identity_evidence", "invalid"
	item.ObservedAt, item.ReceivedAt = nil, nil
	return item
}

func topologyConflict(item NOCTopologyItem) NOCTopologyItem {
	item.Quality, item.Reason, item.Freshness = "conflict", "conflicting_session_evidence", "invalid"
	item.ObservedAt, item.ReceivedAt = nil, nil
	return item
}

func topologyEvidenceID(organization int64, source string, target NOCTopologyTarget, kind, record string, at time.Time) string {
	data := fmt.Sprintf("topology-evidence-v1\x00%d\x00%s\x00%s\x00%s\x00%s\x00%s\x00%s", organization, target.NASID, source, target.Ref, kind, record, at.UTC().Format(time.RFC3339Nano))
	digest := sha256.Sum256([]byte(data))
	return hex.EncodeToString(digest[:])
}
