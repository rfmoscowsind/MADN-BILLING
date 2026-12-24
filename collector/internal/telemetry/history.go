package telemetry

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"strconv"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
)

const MaxHistoryPage = 500
const MaxHistoryPages = 20

var ErrHistoryAdvanced = errors.New("history checkpoint changed; resume the same run")

type HistoryRequest struct {
	Stream
	RunID       string
	From, Until time.Time
}
type HistoryCursor struct {
	Stop time.Time
	ID   int64
}
type HistoryState struct {
	Cursor                        HistoryCursor
	Complete                      bool
	RowsScanned, EvidenceInserted int64
}
type ClosedEvidence struct {
	RecordKey       string
	SessionKey      string
	SubscriberKey   string
	StartedAt       time.Time
	StoppedAt       time.Time
	UpdatedAt       *time.Time
	DurationSeconds *int64
	DownloadBytes   *int64
	UploadBytes     *int64
	Cause           string
}
type ClosedRow struct {
	Cursor   HistoryCursor
	Evidence ClosedEvidence
}

func (q HistoryRequest) validate(now time.Time) error {
	if q.OrganizationID <= 0 || !uuidPattern.MatchString(q.NASID) || q.Source != "radius" || !uuidPattern.MatchString(q.RunID) || q.From.Year() < 2000 || !q.Until.After(q.From) || q.Until.Sub(q.From) > 7*24*time.Hour || q.Until.After(now) || !q.From.Equal(normalizedTime(q.From)) || !q.Until.Equal(normalizedTime(q.Until)) {
		return errors.New("history requires a scoped run UUID and past UTC window of at most 7 days with microsecond precision")
	}
	return nil
}
func cursorAfter(a, b HistoryCursor) bool {
	return a.Stop.After(b.Stop) || a.Stop.Equal(b.Stop) && a.ID > b.ID
}
func (r *RadiusReader) historyFingerprint(q HistoryRequest) string {
	// Bind a resumable run to the configured source endpoint and identity key,
	// without storing credentials. Restored/replaced source DB needs a new run.
	parts := []string{r.address, r.cfg.Host, strconv.Itoa(int(r.cfg.Port)), r.cfg.Database, r.cfg.User, strconv.FormatBool(r.countersVerified)}
	for _, f := range r.cfg.Fallbacks {
		parts = append(parts, f.Host, strconv.Itoa(int(f.Port)))
	}
	return opaque(r.key, q.Stream, "history-source", parts...)
}
func causeLabel(raw *string) string {
	if raw == nil || strings.TrimSpace(*raw) == "" {
		return "unknown"
	}
	s := strings.ToLower(strings.TrimSpace(*raw))
	switch s {
	case "user-request", "lost-carrier", "lost-service", "idle-timeout", "session-timeout", "admin-reset", "admin-reboot", "port-error", "nas-error", "nas-request", "nas-reboot", "nas reboot", "port-unneeded", "port-preempted", "port-suspended", "service-unavailable", "callback", "user-error", "host-request", "supplicant-restart", "reauthentication-failure", "port-reinit", "port-disabled":
		return strings.ReplaceAll(s, " ", "-")
	default:
		return "other"
	}
}
func evidenceDigest(e ClosedEvidence) (string, error) {
	for _, v := range []string{e.RecordKey, e.SessionKey, e.SubscriberKey} {
		b, err := hex.DecodeString(v)
		if err != nil || len(b) != 32 || v != strings.ToLower(v) {
			return "", errors.New("invalid opaque history identity")
		}
	}
	if e.StartedAt.Year() < 2000 || e.StoppedAt.Before(e.StartedAt) || !e.StartedAt.Equal(normalizedTime(e.StartedAt)) || !e.StoppedAt.Equal(normalizedTime(e.StoppedAt)) {
		return "", errors.New("invalid accounting history times")
	}
	if e.UpdatedAt != nil && (e.UpdatedAt.Before(e.StartedAt) || !e.UpdatedAt.Equal(normalizedTime(*e.UpdatedAt))) {
		return "", errors.New("invalid accounting update time")
	}
	for _, v := range []*int64{e.DurationSeconds, e.DownloadBytes, e.UploadBytes} {
		if v != nil && *v < 0 {
			return "", errors.New("invalid accounting history counter")
		}
	}
	if e.Cause != "unknown" && e.Cause != "other" && causeLabel(&e.Cause) != e.Cause {
		return "", errors.New("invalid normalized accounting cause")
	}
	// This type has no maps or observed_at: re-reading the same evidence is idempotent.
	e.StartedAt = normalizedTime(e.StartedAt)
	e.StoppedAt = normalizedTime(e.StoppedAt)
	if e.UpdatedAt != nil {
		t := normalizedTime(*e.UpdatedAt)
		e.UpdatedAt = &t
	}
	b, err := json.Marshal(e)
	if err != nil {
		return "", err
	}
	hash := sha256.Sum256(b)
	return hex.EncodeToString(hash[:]), nil
}
func (r *RadiusReader) ReadClosedPage(ctx context.Context, q HistoryRequest, cursor HistoryCursor, limit int) ([]ClosedRow, bool, error) {
	now := normalizedTime(time.Now())
	if q.validate(now) != nil || limit < 1 || limit > MaxHistoryPage || cursor.ID < 0 || cursor.Stop.Before(q.From) || !cursor.Stop.Before(q.Until) {
		return nil, false, errors.New("invalid history page request")
	}
	conn, e := pgx.ConnectConfig(ctx, r.cfg.Copy())
	if e != nil {
		return nil, false, errors.New("RADIUS history unavailable")
	}
	defer func() {
		c, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		_ = conn.Close(c)
	}()
	tx, e := conn.BeginTx(ctx, pgx.TxOptions{AccessMode: pgx.ReadOnly, IsoLevel: pgx.RepeatableRead})
	if e != nil {
		return nil, false, errors.New("RADIUS history transaction unavailable")
	}
	defer func() {
		c, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		_ = tx.Rollback(c)
	}()
	rows, e := tx.Query(ctx, `SELECT radacctid, CASE WHEN octet_length(acctuniqueid)<=512 THEN acctuniqueid END,
 CASE WHEN octet_length(username)<=512 THEN username END, acctstarttime, acctstoptime, acctupdatetime,
 acctsessiontime, acctinputoctets, acctoutputoctets,
 CASE WHEN octet_length(acctterminatecause)<=64 THEN acctterminatecause END
 FROM public.radacct WHERE nasipaddress=$1::inet
 AND acctstoptime >= $2 AND acctstoptime < $3
 AND (acctstoptime,radacctid) > ($4::timestamptz,$5::bigint)
 ORDER BY acctstoptime,radacctid LIMIT $6`, r.address, q.From, q.Until, cursor.Stop, cursor.ID, limit+1)
	if e != nil {
		return nil, false, errors.New("RADIUS closed history query failed")
	}
	defer rows.Close()
	page := make([]ClosedRow, 0, limit)
	more := false
	for rows.Next() {
		if len(page) == limit {
			more = true
			break
		}
		var rowID int64
		var id, user, cause *string
		var start, stop, updated *time.Time
		var duration, input, output *int64
		if rows.Scan(&rowID, &id, &user, &start, &stop, &updated, &duration, &input, &output, &cause) != nil {
			return nil, false, errors.New("invalid RADIUS history row")
		}
		if rowID <= 0 || id == nil || user == nil || !validIdentity(*id) || !validIdentity(*user) || start == nil || stop == nil || start.Year() < 2000 || stop.Before(*start) || stop.Before(q.From) || !stop.Before(q.Until) {
			// Do not advance past malformed evidence. Operator must resolve source.
			return nil, false, errors.New("malformed closed accounting record; checkpoint retained")
		}
		startAt, stopAt := normalizedTime(*start), normalizedTime(*stop)
		ev := ClosedEvidence{RecordKey: opaque(r.key, q.Stream, "radius-record", *id),
			SessionKey:    opaque(r.key, q.Stream, "radius-session", *id, *user, startAt.Format(time.RFC3339Nano)),
			SubscriberKey: opaque(r.key, q.Stream, "subscriber", *user), StartedAt: startAt, StoppedAt: stopAt, DurationSeconds: positiveOrNil(duration), Cause: causeLabel(cause)}
		if updated != nil && !updated.Before(startAt) && !updated.After(now) {
			u := normalizedTime(*updated)
			ev.UpdatedAt = &u
		}
		if r.countersVerified {
			ev.UploadBytes = positiveOrNil(input)
			ev.DownloadBytes = positiveOrNil(output)
		}
		if _, err := evidenceDigest(ev); err != nil {
			return nil, false, err
		}
		next := HistoryCursor{Stop: stopAt, ID: rowID}
		if !cursorAfter(next, cursor) {
			return nil, false, errors.New("non-monotonic source history page")
		}
		cursor = next
		page = append(page, ClosedRow{Cursor: next, Evidence: ev})
	}
	if rows.Err() != nil {
		return nil, false, errors.New("incomplete RADIUS history page")
	}
	rows.Close()
	if tx.Commit(ctx) != nil {
		return nil, false, errors.New("RADIUS history read not acknowledged")
	}
	return page, !more, nil
}

// SyncHistory is a bounded explicit scan, not an unbounded daemon task.
// Read from source, commit evidence and cursor atomically; after failure re-read.
// A fresh run ID rescans a window for late inserts and corrections.
func (r *Readers) SyncHistory(ctx context.Context, db *Postgres, q HistoryRequest, pageSize, maxPages int, timeout time.Duration) (HistoryState, error) {
	if q.validate(normalizedTime(time.Now())) != nil || pageSize < 1 || pageSize > MaxHistoryPage || maxPages < 1 || maxPages > MaxHistoryPages || timeout <= 0 || timeout > 2*time.Minute {
		return HistoryState{}, errors.New("invalid history sync bounds")
	}
	source := r.radius[q.NASID]
	if source == nil {
		return HistoryState{}, errors.New("history requires an explicitly configured RADIUS reader")
	}
	// Config scopes NAS globally; validate organization here rather than trusting
	// an arbitrary caller-provided scope. Readers captures trusted stream below.
	if r.streams[q.NASID] != q.Stream {
		return HistoryState{}, errors.New("history stream mismatch")
	}
	fingerprint := source.historyFingerprint(q)
	c, cancel := context.WithTimeout(ctx, timeout)
	state, e := db.OpenHistory(c, q, fingerprint)
	cancel()
	if e != nil {
		return state, e
	}
	for i := 0; i < maxPages && !state.Complete; i++ {
		c, cancel = context.WithTimeout(ctx, timeout)
		page, done, err := source.ReadClosedPage(c, q, state.Cursor, pageSize)
		cancel()
		if err != nil {
			return state, err
		}
		c, cancel = context.WithTimeout(ctx, timeout)
		next, err := db.CommitHistoryPage(c, q, fingerprint, state, page, done)
		cancel()
		if err != nil {
			return state, err
		}
		state = next
	}
	return state, nil
}
