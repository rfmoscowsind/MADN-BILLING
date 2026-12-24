package telemetry

import (
	"context"
	"errors"
	"regexp"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgxpool"
)

var ErrNOCScope = errors.New("invalid NOC query scope or window")
var opaqueSubscriber = regexp.MustCompile(`^[0-9a-f]{64}$`)

// NOCScope comes from the trusted authorization boundary, never directly from
// an untrusted HTTP parameter. Source is mandatory to prevent double counting.
type NOCScope struct {
	OrganizationID int64
	NASID          string
	Source         string
}

func (s NOCScope) validate() error {
	if s.OrganizationID <= 0 || !uuidPattern.MatchString(s.NASID) ||
		(s.Source != "routeros" && s.Source != "radius") {
		return ErrNOCScope
	}
	return nil
}

func validateNOCWindow(from, until time.Time, max time.Duration) error {
	if from.Year() < 2000 || !until.After(from) || until.Sub(from) > max ||
		from.After(time.Now().Add(5*time.Second)) || until.After(time.Now().Add(5*time.Second)) ||
		!normalizedTime(from).Equal(from) || !normalizedTime(until).Equal(until) {
		return ErrNOCScope
	}
	return nil
}

type NOCQuery struct{ pool *pgxpool.Pool }

// OpenNOC uses a distinct SELECT-only DB identity. The connection itself is
// read-only even if the operator accidentally supplies a writer DSN.
// This library deliberately exposes no HTTP listener or authentication facade.
func OpenNOC(ctx context.Context, dsn string) (*NOCQuery, error) {
	if dsn == "" {
		return nil, errors.New("dedicated NOC telemetry DSN required")
	}
	cfg, err := pgxpool.ParseConfig(dsn)
	if err != nil {
		return nil, errors.New("invalid NOC telemetry DSN")
	}
	c := cfg.ConnConfig
	if c.Database != "madn_telemetry" && c.Database != "madn_telemetry_test" {
		return nil, errors.New("refusing non-telemetry database")
	}
	if !strings.HasPrefix(c.Host, "/") && (c.TLSConfig == nil || c.TLSConfig.InsecureSkipVerify) {
		return nil, errors.New("remote NOC telemetry requires verified TLS")
	}
	for _, f := range c.Fallbacks {
		if !strings.HasPrefix(f.Host, "/") && (f.TLSConfig == nil || f.TLSConfig.InsecureSkipVerify) {
			return nil, errors.New("insecure NOC telemetry fallback")
		}
	}
	cfg.MaxConns = 2
	cfg.MinConns = 0
	cfg.MinIdleConns = 0
	if c.RuntimeParams == nil {
		c.RuntimeParams = make(map[string]string)
	}
	c.RuntimeParams["default_transaction_read_only"] = "on"
	c.RuntimeParams["statement_timeout"] = "3000"
	c.RuntimeParams["lock_timeout"] = "400"
	c.RuntimeParams["application_name"] = "madn-noc-readonly"
	cfg.AfterConnect = func(ctx context.Context, conn *pgx.Conn) error {
		var version int
		if err := conn.QueryRow(ctx,
			"SELECT version FROM telemetry.schema_version WHERE singleton").Scan(&version); err != nil || version != 3 {
			return errors.New("NOC telemetry schema v3 required")
		}
		return nil
	}
	pool, err := pgxpool.NewWithConfig(ctx, cfg)
	if err != nil {
		return nil, errors.New("NOC telemetry pool unavailable")
	}
	if err := pool.Ping(ctx); err != nil {
		pool.Close()
		return nil, errors.New("NOC telemetry connection or schema unavailable")
	}
	return &NOCQuery{pool: pool}, nil
}

func (q *NOCQuery) Close() { q.pool.Close() }

type NOCPollHealth struct {
	State             string     `json:"state"`
	Reason            string     `json:"reason"`
	Freshness         string     `json:"freshness"`
	ObservationStatus string     `json:"observation_status"`
	ObservedAt        *time.Time `json:"observed_at"`
	ReceivedAt        *time.Time `json:"received_at"`
	ReportedRows      *int       `json:"reported_rows"` // not proof of current online sessions
}

// LatestPoll distinguishes absent, failed, partial and stale evidence.
// "observed" means the last complete poll was fresh, NOT "NAS online".
func (q *NOCQuery) LatestPoll(ctx context.Context, scope NOCScope, asOf time.Time) (NOCPollHealth, error) {
	h := NOCPollHealth{State: "missing", Freshness: "missing", ObservationStatus: "unknown"}
	if scope.validate() != nil || asOf.IsZero() {
		return h, ErrNOCScope
	}
	var observed, received time.Time
	var count int
	var freshness int64
	err := q.pool.QueryRow(ctx, `
		SELECT observed_at,received_at,state,reason,freshness_ms,session_count
		FROM telemetry.polls WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3
		ORDER BY observed_at DESC LIMIT 1`,
		scope.OrganizationID, scope.NASID, scope.Source).
		Scan(&observed, &received, &h.State, &h.Reason, &freshness, &count)
	if errors.Is(err, pgx.ErrNoRows) {
		return h, nil
	}
	if err != nil {
		return NOCPollHealth{}, errors.New("NOC latest poll unavailable")
	}
	observed, received = observed.UTC(), received.UTC()
	h.ObservedAt, h.ReceivedAt, h.ReportedRows = &observed, &received, &count
	h.Freshness = "stale"
	if !observed.After(asOf) && asOf.Sub(observed) <= time.Duration(freshness)*time.Millisecond {
		h.Freshness = "fresh"
		if h.State == "complete" {
			h.ObservationStatus = "observed"
		}
	}
	return h, nil
}

type NOCTrafficBucket struct {
	BucketUTC        time.Time `json:"bucket_utc"`
	Samples          int64     `json:"samples"`
	ValidIntervals   int64     `json:"valid_intervals"`
	Repeated         int64     `json:"repeated"`
	First            int64     `json:"first"`
	Gap              int64     `json:"gap"`
	Reset            int64     `json:"reset"`
	Unknown          int64     `json:"unknown"`
	BoundaryExcluded int64     `json:"boundary_excluded"`
	DownloadBytes    *string   `json:"download_bytes"` // decimal: PostgreSQL bigint SUM is numeric, never float
	UploadBytes      *string   `json:"upload_bytes"`
}

// Traffic is a sampled, non-billing estimate from one NAS + one source +
// one opaque subscriber, not a union of router and RADIUS totals. Empty buckets
// are OMITTED; the client must not substitute zero for unobserved intervals.
// Window is at most 24 hours; bins are fixed to 5 minutes, max 289/290 bins.
// Read every scoped poll in that window plus its exact predecessor; filtering
// polls by subscriber would hide failed polls and incorrectly bridge gaps.
// The classification below is kept in parity with 001_observations.sql.
func (q *NOCQuery) Traffic(ctx context.Context, scope NOCScope, subscriber string,
	from, until time.Time) ([]NOCTrafficBucket, error) {
	if scope.validate() != nil || !opaqueSubscriber.MatchString(subscriber) ||
		validateNOCWindow(from, until, 24*time.Hour) != nil {
		return nil, ErrNOCScope
	}
	rows, err := q.pool.Query(ctx, `
		WITH window_polls AS MATERIALIZED (
			SELECT observed_at,organization_id,nas_id,source,state,freshness_ms,max_gap_ms
			FROM telemetry.polls
			WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3
			  AND observed_at >= $5 AND observed_at < $6
			UNION ALL
			(
				SELECT observed_at,organization_id,nas_id,source,state,freshness_ms,max_gap_ms
				FROM telemetry.polls
				WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND observed_at < $5
				ORDER BY observed_at DESC LIMIT 1
			)
		), ordered AS (
			SELECT *,
				lag(observed_at) OVER w AS previous_at,
				lag(state) OVER w AS previous_state,
				lag(freshness_ms) OVER w AS previous_freshness_ms
			FROM window_polls
			WINDOW w AS (PARTITION BY organization_id,nas_id,source ORDER BY observed_at)
		), pairs AS (
			SELECT s.*,p.previous_at,p.max_gap_ms,p.freshness_ms,p.previous_freshness_ms,p.state,p.previous_state,
				CASE WHEN s.source='radius' THEN s.sampled_at ELSE coalesce(s.sampled_at,s.observed_at) END AS counter_at,
				CASE WHEN s.source='radius' THEN old.sampled_at ELSE coalesce(old.sampled_at,old.observed_at) END AS previous_counter_at,
				old.started_at AS previous_started_at,
				old.session_key AS previous_session,old.subscriber_key AS previous_subscriber,
				old.uptime_seconds AS previous_uptime,old.download_bytes AS previous_download,
				old.upload_bytes AS previous_upload
			FROM telemetry.session_samples s
			JOIN ordered p USING (organization_id,nas_id,source,observed_at)
			LEFT JOIN telemetry.session_samples old ON old.organization_id=s.organization_id AND old.nas_id=s.nas_id
				AND old.source=s.source AND old.session_key=s.session_key AND old.observed_at=p.previous_at
			WHERE s.organization_id=$1 AND s.nas_id=$2::uuid AND s.source=$3
			  AND s.subscriber_key=$4 AND s.observed_at >= $5 AND s.observed_at < $6
		), classified AS (
			SELECT *,
				CASE
					WHEN state <> 'complete' THEN 'gap'
					WHEN previous_at IS NULL THEN 'first'
					WHEN previous_state <> 'complete' OR previous_session IS NULL
						OR observed_at - previous_at > max_gap_ms * interval '1 millisecond' THEN 'gap'
					WHEN previous_subscriber <> subscriber_key OR previous_started_at IS DISTINCT FROM started_at THEN 'reset'
					WHEN counter_at IS NULL OR previous_counter_at IS NULL
						OR observed_at - counter_at > freshness_ms * interval '1 millisecond'
						OR previous_at - previous_counter_at > previous_freshness_ms * interval '1 millisecond' THEN 'unknown'
					WHEN counter_at < previous_counter_at THEN 'reset'
					WHEN uptime_seconds IS NULL OR previous_uptime IS NULL OR download_bytes IS NULL OR upload_bytes IS NULL
						OR previous_download IS NULL OR previous_upload IS NULL THEN 'unknown'
					WHEN uptime_seconds < previous_uptime OR download_bytes < previous_download OR upload_bytes < previous_upload THEN 'reset'
					WHEN counter_at = previous_counter_at THEN
						CASE WHEN uptime_seconds=previous_uptime AND download_bytes=previous_download AND upload_bytes=previous_upload
							THEN 'repeat' ELSE 'unknown' END
					WHEN counter_at - previous_counter_at > max_gap_ms * interval '1 millisecond' THEN 'gap'
					ELSE 'ok'
				END AS quality
			FROM pairs
		), scoped AS (
			SELECT date_bin(interval '5 minutes', observed_at,
				timestamptz '2000-01-01 00:00:00+00') AS bucket,
				quality,
				CASE WHEN quality='ok' THEN download_bytes-previous_download END AS download_delta_bytes,
				CASE WHEN quality='ok' THEN upload_bytes-previous_upload END AS upload_delta_bytes,
				(quality='ok' AND previous_counter_at >= $5::timestamptz
				 AND counter_at < $6::timestamptz
				 AND counter_at > previous_counter_at) AS accepted
			FROM classified
		)
		SELECT bucket, count(*)::bigint,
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
		scope.OrganizationID, scope.NASID, scope.Source, subscriber, from, until)
	if err != nil {
		return nil, errors.New("NOC sampled traffic unavailable")
	}
	defer rows.Close()
	out := make([]NOCTrafficBucket, 0)
	for rows.Next() {
		var b NOCTrafficBucket
		if err = rows.Scan(&b.BucketUTC, &b.Samples, &b.ValidIntervals,
			&b.Repeated, &b.First, &b.Gap, &b.Reset, &b.Unknown,
			&b.BoundaryExcluded, &b.DownloadBytes, &b.UploadBytes); err != nil {
			return nil, errors.New("NOC traffic response invalid")
		}
		b.BucketUTC = b.BucketUTC.UTC()
		out = append(out, b)
	}
	if rows.Err() != nil {
		return nil, errors.New("NOC traffic read incomplete")
	}
	return out, nil
}
