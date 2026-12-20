package telemetry

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
)

type RetentionPreset struct {
	RawDays    int `json:"raw_days"`
	MinuteDays int `json:"minute_days"`
	HourMonths int `json:"hour_months"`
	DayYears   int `json:"day_years"`
}

var RetentionPresets = map[string]RetentionPreset{
	"hemat": {7, 30, 6, 1}, "standard": {30, 90, 12, 2}, "extended": {90, 180, 24, 5},
}

// Calendar retention clamps a month-end or leap-day to the target month's last
// day. time.AddDate normalizes overflow into the following month, which would
// expire several days earlier than the approved calendar retention period.
func retentionCalendarCutoff(now time.Time, months, years int) time.Time {
	day := now.UTC().Day()
	target := time.Date(now.UTC().Year()-years, now.UTC().Month()-time.Month(months), 1, 0, 0, 0, 0, time.UTC)
	last := time.Date(target.Year(), target.Month()+1, 0, 0, 0, 0, 0, time.UTC).Day()
	if day > last {
		day = last
	}
	return time.Date(target.Year(), target.Month(), day, 0, 0, 0, 0, time.UTC)
}

type RetentionConfig struct {
	Stream
	Preset             string `json:"preset"`
	PolicyVersion      int    `json:"policy_version"`
	StorageBudgetBytes int64  `json:"storage_budget_bytes"`
	Purge              bool   `json:"purge"`
	BackupFile         string `json:"backup_file,omitempty"`
}

type RetentionResult struct {
	DayUTC           time.Time `json:"day_utc"`
	Samples          int64     `json:"samples"`
	Polls            int64     `json:"polls"`
	Rollups          int64     `json:"rollups"`
	PurgedSamples    int64     `json:"purged_samples"`
	PurgedPolls      int64     `json:"purged_polls"`
	PurgedRollups    int64     `json:"purged_rollups"`
	BackupRestored   bool      `json:"backup_restored"`
	PreviouslyPurged bool      `json:"previously_purged"`
}

func (c RetentionConfig) Validate(day time.Time) error {
	_, found := RetentionPresets[c.Preset]
	if (NOCScope{c.OrganizationID, c.NASID, c.Source}).validate() != nil || !found || c.PolicyVersion < 1 ||
		c.StorageBudgetBytes < 1 || day.Year() < 2000 || !day.Equal(day.UTC().Truncate(24*time.Hour)) ||
		day.Add(24*time.Hour).After(time.Now().UTC()) || (c.Purge && c.BackupFile == "") {
		return errors.New("invalid retention scope, policy, capacity or day")
	}
	return nil
}

func maintenanceConnection(ctx context.Context, dsn string, restore bool) (*pgx.Conn, error) {
	c, err := pgx.ParseConfig(dsn)
	if err != nil || dsn == "" {
		return nil, errors.New("maintenance database unavailable")
	}
	allowed := c.Database == "madn_telemetry" || c.Database == "madn_telemetry_test"
	if restore {
		allowed = c.Database == "madn_telemetry_restore_test" || c.Database == "madn_telemetry_restore_verify"
	}
	if !allowed || (!strings.HasPrefix(c.Host, "/") && (c.TLSConfig == nil || c.TLSConfig.InsecureSkipVerify)) {
		return nil, errors.New("dedicated maintenance database and verified TLS required")
	}
	for _, f := range c.Fallbacks {
		if !strings.HasPrefix(f.Host, "/") && (f.TLSConfig == nil || f.TLSConfig.InsecureSkipVerify) {
			return nil, errors.New("insecure maintenance fallback")
		}
	}
	if c.RuntimeParams == nil {
		c.RuntimeParams = map[string]string{}
	}
	c.RuntimeParams["timezone"] = "UTC"
	c.RuntimeParams["statement_timeout"] = "60000"
	c.RuntimeParams["lock_timeout"] = "5000"
	c.RuntimeParams["application_name"] = "madn-telemetry-maintenance"
	if restore {
		c.RuntimeParams["default_transaction_read_only"] = "on"
	}
	conn, err := pgx.ConnectConfig(ctx, c)
	if err != nil {
		return nil, errors.New("maintenance connection unavailable")
	}
	return conn, nil
}

func rawFingerprint(ctx context.Context, tx pgx.Tx, c RetentionConfig, day time.Time) (string, error) {
	h := sha256.New()
	// Include the exact predecessor used for interval classification.
	for _, query := range []string{
		`SELECT row_to_json(p)::text FROM telemetry.polls p WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND
		 ((observed_at >= $4 AND observed_at < $5) OR observed_at=(SELECT max(observed_at) FROM telemetry.polls WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND observed_at<$4)) ORDER BY observed_at`,
		`SELECT row_to_json(s)::text FROM telemetry.session_samples s WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND
		 ((observed_at >= $4 AND observed_at < $5) OR observed_at=(SELECT max(observed_at) FROM telemetry.polls WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND observed_at<$4)) ORDER BY observed_at,session_key`,
	} {
		rows, e := tx.Query(ctx, query, c.OrganizationID, c.NASID, c.Source, day, day.Add(24*time.Hour))
		if e != nil {
			return "", errors.New("retention evidence unavailable")
		}
		for rows.Next() {
			var value string
			if rows.Scan(&value) != nil {
				rows.Close()
				return "", errors.New("retention evidence invalid")
			}
			_, _ = io.WriteString(h, value)
			_, _ = h.Write([]byte{0})
		}
		e = rows.Err()
		rows.Close()
		if e != nil {
			return "", errors.New("retention evidence incomplete")
		}
		_, _ = h.Write([]byte{1})
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

func rollupFingerprint(ctx context.Context, tx pgx.Tx, c RetentionConfig, day time.Time) (string, error) {
	h := sha256.New()
	rows, e := tx.Query(ctx, `SELECT row_to_json(r)::text FROM telemetry.traffic_rollups r WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND bucket_utc >= $4 AND bucket_utc < $5 ORDER BY subscriber_key,resolution_seconds,bucket_utc`, c.OrganizationID, c.NASID, c.Source, day, day.Add(24*time.Hour))
	if e != nil {
		return "", errors.New("rollup evidence unavailable")
	}
	defer rows.Close()
	for rows.Next() {
		var s string
		if rows.Scan(&s) != nil {
			return "", errors.New("rollup evidence invalid")
		}
		_, _ = io.WriteString(h, s)
		_, _ = h.Write([]byte{0})
	}
	if rows.Err() != nil {
		return "", errors.New("rollup evidence incomplete")
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

func backupDigest(path string) (string, error) {
	info, e := os.Lstat(path)
	if e != nil || !info.Mode().IsRegular() || info.Mode().Perm()&0077 != 0 || info.Size() < 1 {
		return "", errors.New("private backup archive required")
	}
	f, e := os.Open(path)
	if e != nil {
		return "", errors.New("backup unavailable")
	}
	defer f.Close()
	h := sha256.New()
	if _, e = io.Copy(h, f); e != nil {
		return "", errors.New("backup unreadable")
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

// MaintainRetentionDay never connects to core, AAA, or a network device. The
// separate owner-run process performs one UTC day under an exclusive stream
// fence. Purge additionally compares a real restored database with the source.
func MaintainRetentionDay(ctx context.Context, dsn, restoreDSN string, c RetentionConfig, day time.Time) (RetentionResult, error) {
	out := RetentionResult{DayUTC: day.UTC()}
	if e := c.Validate(day); e != nil {
		return out, e
	}
	conn, e := maintenanceConnection(ctx, dsn, false)
	if e != nil {
		return out, e
	}
	defer conn.Close(context.Background())
	tx, e := conn.Begin(ctx)
	if e != nil {
		return out, errors.New("maintenance transaction unavailable")
	}
	defer tx.Rollback(context.Background())
	args := []any{c.OrganizationID, c.NASID, c.Source, day, day.Add(24 * time.Hour)}
	if _, e = tx.Exec(ctx, `SELECT pg_advisory_xact_lock(hashtextextended('telemetry-retention:'||$1::bigint||':'||$2::uuid||':'||$3::text,0))`, args[:3]...); e != nil {
		return out, errors.New("retention stream busy")
	}
	var size int64
	if e = tx.QueryRow(ctx, `SELECT pg_database_size(current_database())`).Scan(&size); e != nil || size > c.StorageBudgetBytes {
		return out, errors.New("retention capacity validation failed")
	}
	var purged *time.Time
	e = tx.QueryRow(ctx, `SELECT raw_purged_at FROM telemetry.retention_windows WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND day_utc=$4 FOR UPDATE`, args[:4]...).Scan(&purged)
	if e != nil && !errors.Is(e, pgx.ErrNoRows) {
		return out, errors.New("retention schema unavailable")
	}
	out.PreviouslyPurged = purged != nil
	var fingerprint string
	if out.PreviouslyPurged {
		if !c.Purge {
			return out, errors.New("expired raw window cannot be refreshed")
		}
		fingerprint, e = rollupFingerprint(ctx, tx, c, day)
	} else {
		fingerprint, e = rawFingerprint(ctx, tx, c, day)
		if e != nil {
			return out, e
		}
		if e = tx.QueryRow(ctx, `SELECT count(*) FROM telemetry.session_samples WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND observed_at >= $4 AND observed_at < $5`, args...).Scan(&out.Samples); e != nil {
			return out, errors.New("sample coverage unavailable")
		}
		if e = tx.QueryRow(ctx, `SELECT count(*) FROM telemetry.polls WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND observed_at >= $4 AND observed_at < $5`, args...).Scan(&out.Polls); e != nil {
			return out, errors.New("poll coverage unavailable")
		}
		if _, e = tx.Exec(ctx, `DELETE FROM telemetry.traffic_rollups WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND bucket_utc >= $4 AND bucket_utc < $5`, args...); e != nil {
			return out, errors.New("rollup refresh unavailable")
		}
		tag, e := tx.Exec(ctx, refreshRollupsSQL, args...)
		if e != nil {
			return out, fmt.Errorf("rollup refresh failed: %w", e)
		}
		out.Rollups = tag.RowsAffected()
		for _, resolution := range []int{60, 3600, 86400} {
			var coverage int64
			e = tx.QueryRow(ctx, `SELECT COALESCE(sum(samples),0)::bigint FROM telemetry.traffic_rollups WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND bucket_utc >= $4 AND bucket_utc < $5 AND resolution_seconds=$6`, append(args, resolution)...).Scan(&coverage)
			if e != nil || coverage != out.Samples {
				return out, errors.New("aggregate coverage mismatch")
			}
		}
		_, e = tx.Exec(ctx, `INSERT INTO telemetry.retention_windows (organization_id,nas_id,source,day_utc,raw_samples,raw_polls,source_sha256,refreshed_at)
		 VALUES ($1,$2::uuid,$3,$4,$5,$6,$7,clock_timestamp()) ON CONFLICT (organization_id,nas_id,source,day_utc)
		 DO UPDATE SET raw_samples=EXCLUDED.raw_samples,raw_polls=EXCLUDED.raw_polls,source_sha256=EXCLUDED.source_sha256,refreshed_at=EXCLUDED.refreshed_at`, c.OrganizationID, c.NASID, c.Source, day, out.Samples, out.Polls, fingerprint)
	}
	if e != nil {
		return out, errors.New("retention receipt failed")
	}
	if c.Purge {
		preset := RetentionPresets[c.Preset]
		now := time.Now().UTC().Truncate(24 * time.Hour)
		until := day.Add(24 * time.Hour)
		if until.After(now.AddDate(0, 0, -preset.RawDays)) {
			return out, errors.New("raw window is inside retention")
		}
		archiveHash, e := backupDigest(c.BackupFile)
		if e != nil {
			return out, e
		}
		restore, e := maintenanceConnection(ctx, restoreDSN, true)
		if e != nil {
			return out, e
		}
		defer restore.Close(context.Background())
		rtx, e := restore.BeginTx(ctx, pgx.TxOptions{IsoLevel: pgx.RepeatableRead, AccessMode: pgx.ReadOnly})
		if e != nil {
			return out, errors.New("restore verification unavailable")
		}
		defer rtx.Rollback(context.Background())
		var restored string
		if out.PreviouslyPurged {
			restored, e = rollupFingerprint(ctx, rtx, c, day)
		} else {
			restored, e = rawFingerprint(ctx, rtx, c, day)
		}
		if e != nil || restored != fingerprint {
			return out, errors.New("restored telemetry differs from source")
		}
		out.BackupRestored = true
		if !out.PreviouslyPurged {
			// Keep one boundary poll with its samples for the following day's exact predecessor.
			for _, table := range []string{"session_samples", "polls"} {
				tag, e := tx.Exec(ctx, `DELETE FROM telemetry.`+table+` WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND observed_at >= $4 AND observed_at < $5
				 AND observed_at <> (SELECT max(observed_at) FROM telemetry.polls WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND observed_at >= $4 AND observed_at < $5)`, args...)
				if e != nil {
					return out, errors.New("raw purge failed")
				}
				if table == "session_samples" {
					out.PurgedSamples = tag.RowsAffected()
				} else {
					out.PurgedPolls = tag.RowsAffected()
				}
			}
		}
		for resolution, cutoff := range map[int]time.Time{60: now.AddDate(0, 0, -preset.MinuteDays), 3600: retentionCalendarCutoff(now, preset.HourMonths, 0), 86400: retentionCalendarCutoff(now, 0, preset.DayYears)} {
			if until.After(cutoff) {
				continue
			}
			tag, e := tx.Exec(ctx, `DELETE FROM telemetry.traffic_rollups WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND bucket_utc >= $4 AND bucket_utc < $5 AND resolution_seconds=$6`, append(args, resolution)...)
			if e != nil {
				return out, errors.New("aggregate expiry failed")
			}
			out.PurgedRollups += tag.RowsAffected()
		}
		_, e = tx.Exec(ctx, `UPDATE telemetry.retention_windows SET raw_purged_at=COALESCE(raw_purged_at,clock_timestamp()),policy_version=$5,preset=$6,backup_sha256=$7,restore_verified_at=clock_timestamp() WHERE organization_id=$1 AND nas_id=$2::uuid AND source=$3 AND day_utc=$4`, c.OrganizationID, c.NASID, c.Source, day, c.PolicyVersion, c.Preset, archiveHash)
		if e != nil {
			return out, errors.New("purge receipt failed")
		}
		// Once every intervening day is sealed, only the latest boundary is
		// needed. Keep a predecessor across unprocessed days; do not turn a
		// real gap/reset into a fabricated first observation.
		for _, table := range []string{"session_samples", "polls"} {
			tag, cleanupErr := tx.Exec(ctx, `WITH anchor AS (
                SELECT max(p.observed_at) at FROM telemetry.polls p
                JOIN telemetry.retention_windows w ON w.organization_id=p.organization_id AND w.nas_id=p.nas_id AND w.source=p.source
                    AND p.observed_at>=w.day_utc AND p.observed_at<w.day_utc+interval '1 day'
                WHERE p.organization_id=$1 AND p.nas_id=$2::uuid AND p.source=$3 AND w.raw_purged_at IS NOT NULL
            ), candidates AS MATERIALIZED (
                SELECT p.observed_at FROM telemetry.polls p CROSS JOIN anchor a
                WHERE p.organization_id=$1 AND p.nas_id=$2::uuid AND p.source=$3 AND p.observed_at<a.at
                AND NOT EXISTS (
                    SELECT 1 FROM generate_series(date_trunc('day',p.observed_at),date_trunc('day',a.at),interval '1 day') d(day)
                    LEFT JOIN telemetry.retention_windows w ON w.organization_id=$1 AND w.nas_id=$2::uuid AND w.source=$3 AND w.day_utc=d.day
                    WHERE w.raw_purged_at IS NULL
                )
            ) DELETE FROM telemetry.`+table+` r USING candidates c
              WHERE r.organization_id=$1 AND r.nas_id=$2::uuid AND r.source=$3 AND r.observed_at=c.observed_at`, args[:3]...)
			if cleanupErr != nil {
				return out, errors.New("retention boundary cleanup failed")
			}
			if table == "session_samples" {
				out.PurgedSamples += tag.RowsAffected()
			} else {
				out.PurgedPolls += tag.RowsAffected()
			}
		}
	}
	if e = tx.Commit(ctx); e != nil {
		return out, errors.New("retention commit not acknowledged; inspect receipt")
	}
	return out, nil
}
