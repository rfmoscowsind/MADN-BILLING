package telemetry

import (
	"context"
	"errors"
	"time"
)

// NOCHistoryCursor orders by last matching stop timestamp descending, then
// opaque record ID ascending. Cursor is never interpreted as authorization.
type NOCHistoryCursor struct {
	LastReportedStop time.Time `json:"last_reported_stop"`
	RecordKey        string    `json:"record_key"`
}

type NOCHistoryItem struct {
	RecordKey        string
	LastReportedStop time.Time
	Quality          string // reported or conflict
	EvidenceVersions int64
	StartedAt        *time.Time
	StoppedAt        *time.Time
	DurationSeconds  *int64
	DownloadBytes    *int64
	UploadBytes      *int64
	TerminateCause   *string
}

type NOCHistoryPage struct {
	Items []NOCHistoryItem
	Next  *NOCHistoryCursor
}

// ClosedSessions reads source-reported stops, not proven disconnect events.
// Any conflicting evidence version redacts all ambiguous measures. Pagination
// never collapses or counts multiple evidence revisions as distinct sessions.
// This does NOT combine final per-session totals with active sampled traffic.
func (q *NOCQuery) ClosedSessions(ctx context.Context, scope NOCScope,
	subscriber string, from, until time.Time, limit int,
	cursor *NOCHistoryCursor) (NOCHistoryPage, error) {
	return q.closedSessions(ctx, scope, subscriber, from, until, limit, cursor, nil)
}

// ClosedSessionsOwned additionally enforces the verified identity ownership
// boundary. Full-session counters cannot be attributed to the current service
// when any evidence says that the session began before ownership or belonged
// to another subscriber. Exclude those records before pagination; never hide
// their conflicting versions and then present an apparently valid total.
func (q *NOCQuery) ClosedSessionsOwned(ctx context.Context, scope NOCScope,
	subscriber string, ownershipStart, from, until time.Time, limit int,
	cursor *NOCHistoryCursor) (NOCHistoryPage, error) {
	if ownershipStart.Year() < 2000 || ownershipStart.After(from) ||
		!normalizedTime(ownershipStart).Equal(ownershipStart) {
		return NOCHistoryPage{}, ErrNOCScope
	}
	return q.closedSessions(ctx, scope, subscriber, from, until, limit, cursor, &ownershipStart)
}

func (q *NOCQuery) closedSessions(ctx context.Context, scope NOCScope,
	subscriber string, from, until time.Time, limit int,
	cursor *NOCHistoryCursor, ownershipStart *time.Time) (NOCHistoryPage, error) {
	if scope.validate() != nil || scope.Source != "radius" ||
		!opaqueSubscriber.MatchString(subscriber) ||
		validateNOCWindow(from, until, 7*24*time.Hour) != nil ||
		limit < 1 || limit > 100 {
		return NOCHistoryPage{}, ErrNOCScope
	}
	var afterStop any
	var afterKey any
	if cursor != nil {
		if !opaqueSubscriber.MatchString(cursor.RecordKey) ||
			cursor.LastReportedStop.Before(from) || !cursor.LastReportedStop.Before(until) ||
			!normalizedTime(cursor.LastReportedStop).Equal(cursor.LastReportedStop) {
			return NOCHistoryPage{}, ErrNOCScope
		}
		afterStop, afterKey = cursor.LastReportedStop, cursor.RecordKey
	}
	rows, err := q.pool.Query(ctx, `
		WITH scoped AS (
			SELECT record_key, max(stopped_at) AS last_stop
			FROM telemetry.closed_session_evidence selected
			WHERE selected.organization_id=$1 AND selected.nas_id=$2::uuid AND selected.subscriber_key=$3
			  AND selected.stopped_at >= $4 AND selected.stopped_at < $5
			  AND ($9::timestamptz IS NULL OR NOT EXISTS (
				SELECT 1 FROM telemetry.closed_session_evidence other
				WHERE other.organization_id=$1 AND other.nas_id=$2::uuid
				  AND other.record_key=selected.record_key
				  AND (other.subscriber_key<>$3 OR other.started_at<$9::timestamptz)
			  ))
			GROUP BY record_key
		),
		page AS (
			SELECT record_key,last_stop FROM scoped
			WHERE $6::timestamptz IS NULL OR last_stop < $6::timestamptz
				OR (last_stop=$6::timestamptz AND record_key > $7::text)
			ORDER BY last_stop DESC,record_key ASC LIMIT $8
		)
		SELECT page.record_key,page.last_stop,count(*)::bigint,
			CASE WHEN count(*)=1 THEN 'reported' ELSE 'conflict' END,
			CASE WHEN count(*)=1 THEN min(e.started_at) END,
			CASE WHEN count(*)=1 THEN min(e.stopped_at) END,
			CASE WHEN count(*)=1 THEN min(e.duration_seconds) END,
			CASE WHEN count(*)=1 THEN min(e.download_bytes) END,
			CASE WHEN count(*)=1 THEN min(e.upload_bytes) END,
			CASE WHEN count(*)=1 THEN min(e.terminate_cause) END
		FROM page JOIN telemetry.closed_session_evidence e
		  ON e.organization_id=$1 AND e.nas_id=$2::uuid AND e.record_key=page.record_key
		GROUP BY page.record_key,page.last_stop
		ORDER BY page.last_stop DESC,page.record_key ASC`,
		scope.OrganizationID, scope.NASID, subscriber, from, until,
		afterStop, afterKey, limit+1, ownershipStart)
	if err != nil {
		return NOCHistoryPage{}, errors.New("NOC history unavailable")
	}
	defer rows.Close()
	page := NOCHistoryPage{Items: make([]NOCHistoryItem, 0, limit)}
	for rows.Next() {
		var item NOCHistoryItem
		if err = rows.Scan(&item.RecordKey, &item.LastReportedStop,
			&item.EvidenceVersions, &item.Quality,
			&item.StartedAt, &item.StoppedAt, &item.DurationSeconds,
			&item.DownloadBytes, &item.UploadBytes, &item.TerminateCause); err != nil {
			return NOCHistoryPage{}, errors.New("NOC history response invalid")
		}
		item.LastReportedStop = item.LastReportedStop.UTC()
		if item.StartedAt != nil {
			t := item.StartedAt.UTC()
			item.StartedAt = &t
		}
		if item.StoppedAt != nil {
			t := item.StoppedAt.UTC()
			item.StoppedAt = &t
		}
		page.Items = append(page.Items, item)
	}
	if rows.Err() != nil {
		return NOCHistoryPage{}, errors.New("NOC history read incomplete")
	}
	if len(page.Items) > limit {
		page.Items = page.Items[:limit]
		last := page.Items[len(page.Items)-1]
		page.Next = &NOCHistoryCursor{LastReportedStop: last.LastReportedStop, RecordKey: last.RecordKey}
	}
	return page, nil
}
