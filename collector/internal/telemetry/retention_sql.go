package telemetry

// Preserve source/time/quality classification used by Traffic; aggregate all subscriber streams.
// Keep the small ordered-poll result and parameterize the exact predecessor
// lookup. Without this boundary Timescale can scan a session's whole history
// for every sample, applying the previous timestamp only as a join filter.
// OFFSET 0 preserves all matching rows while retaining the lookup boundary;
// the primary key already guarantees at most one exact predecessor.
const refreshRollupsSQL = `WITH window_polls AS MATERIALIZED (
			SELECT observed_at,organization_id,nas_id,source,state,freshness_ms,max_gap_ms
			FROM telemetry.polls
			WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3
			  AND observed_at >= $4 AND observed_at < $5
			UNION ALL
			(
				SELECT observed_at,organization_id,nas_id,source,state,freshness_ms,max_gap_ms
				FROM telemetry.polls
				WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND observed_at < $4
				ORDER BY observed_at DESC LIMIT 1
			)
		), ordered AS MATERIALIZED (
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
			LEFT JOIN LATERAL (
				SELECT old.* FROM telemetry.session_samples old
				WHERE old.organization_id=s.organization_id AND old.nas_id=s.nas_id
					AND old.source=s.source AND old.session_key=s.session_key AND old.observed_at=p.previous_at
				OFFSET 0
			) old ON true
			WHERE s.organization_id=$1 AND s.nas_id=$2::uuid AND s.source=$3
			  AND s.observed_at >= $4 AND s.observed_at < $5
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
		)
INSERT INTO telemetry.traffic_rollups
(organization_id,nas_id,source,subscriber_key,resolution_seconds,bucket_utc,
 samples,valid_intervals,repeated,first,gap,reset,unknown,first_counter_at,last_counter_at,download_bytes,upload_bytes)
SELECT organization_id,nas_id,source,subscriber_key,resolution,
 date_bin(make_interval(secs=>resolution),observed_at,timestamptz '2000-01-01 00:00:00+00'),
 count(*)::bigint,
 count(*) FILTER (WHERE quality='ok')::bigint,
 count(*) FILTER (WHERE quality='repeat')::bigint,
 count(*) FILTER (WHERE quality='first')::bigint,
 count(*) FILTER (WHERE quality='gap')::bigint,
 count(*) FILTER (WHERE quality='reset')::bigint,
 count(*) FILTER (WHERE quality='unknown')::bigint,
 min(previous_counter_at) FILTER (WHERE quality='ok'),
 max(counter_at) FILTER (WHERE quality='ok'),
 sum(download_bytes-previous_download) FILTER (WHERE quality='ok'),
 sum(upload_bytes-previous_upload) FILTER (WHERE quality='ok')
FROM classified CROSS JOIN (VALUES (60),(3600),(86400)) resolutions(resolution)
GROUP BY organization_id,nas_id,source,subscriber_key,resolution,
 date_bin(make_interval(secs=>resolution),observed_at,timestamptz '2000-01-01 00:00:00+00')
`
