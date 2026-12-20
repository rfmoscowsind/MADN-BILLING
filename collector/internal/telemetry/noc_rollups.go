package telemetry

import (
    "context"
    "errors"
    "time"
)

func rollupResolution(seconds int) bool { return seconds == 60 || seconds == 3600 || seconds == 86400 }

// TrafficRollups reads retained estimates only. It neither falls back to raw
// data nor fills missing buckets with zero. Entire buckets must fit the query
// window, and counter intervals must be contained within current ownership.
// Excluding an entire boundary aggregate is conservative: raw rows may already
// have expired, so splitting a sum across different owners is not defensible.
func (q *NOCQuery) TrafficRollups(ctx context.Context, scope NOCScope, subscriber string,
    ownershipStart, from, until time.Time, seconds int) ([]NOCTrafficBucket, error) {
    if scope.validate() != nil || !opaqueSubscriber.MatchString(subscriber) || !rollupResolution(seconds) ||
        ownershipStart.After(from) || ownershipStart.Year() < 2000 || !normalizedTime(ownershipStart).Equal(ownershipStart) ||
        validateNOCWindow(from, until, time.Duration(seconds)*500*time.Second) != nil {
        return nil, ErrNOCScope
    }
    rows, err := q.pool.Query(ctx, `
        SELECT bucket_utc,samples,
          CASE WHEN first_counter_at >= $5 AND last_counter_at < $6 THEN valid_intervals ELSE 0 END,
          repeated,first,gap,reset,unknown,
          CASE WHEN first_counter_at >= $5 AND last_counter_at < $6 THEN 0 ELSE valid_intervals END,
          CASE WHEN first_counter_at >= $5 AND last_counter_at < $6 THEN download_bytes::text END,
          CASE WHEN first_counter_at >= $5 AND last_counter_at < $6 THEN upload_bytes::text END
        FROM telemetry.traffic_rollups
        WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND subscriber_key=$4
          AND bucket_utc >= $5 AND bucket_utc + $7 * interval '1 second' <= $6
          AND resolution_seconds=$7
        ORDER BY bucket_utc LIMIT 500`, scope.OrganizationID, scope.NASID, scope.Source, subscriber, from, until, seconds)
    if err != nil { return nil, errors.New("NOC retained traffic unavailable") }
    defer rows.Close()
    out := make([]NOCTrafficBucket,0)
    for rows.Next() {
        var b NOCTrafficBucket
        if err = rows.Scan(&b.BucketUTC,&b.Samples,&b.ValidIntervals,&b.Repeated,&b.First,&b.Gap,&b.Reset,&b.Unknown,
            &b.BoundaryExcluded,&b.DownloadBytes,&b.UploadBytes); err != nil {
            return nil, errors.New("NOC retained traffic response invalid")
        }
        b.BucketUTC=b.BucketUTC.UTC()
        out=append(out,b)
    }
    if rows.Err()!=nil { return nil, errors.New("NOC retained traffic read incomplete") }
    return out,nil
}
