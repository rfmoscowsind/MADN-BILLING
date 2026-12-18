package telemetry

import (
	"context"
	"errors"
	"time"

	"github.com/jackc/pgx/v5"
)

func historyRollback(tx pgx.Tx) {
	c, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	_ = tx.Rollback(c)
}
func (p *Postgres) OpenHistory(ctx context.Context, q HistoryRequest, fingerprint string) (HistoryState, error) {
	var state HistoryState
	if q.validate(normalizedTime(time.Now())) != nil {
		return state, errors.New("invalid history window")
	}
	tx, e := p.pool.Begin(ctx)
	if e != nil {
		return state, errors.New("history destination unavailable")
	}
	defer historyRollback(tx)
	_, e = tx.Exec(ctx, "INSERT INTO telemetry.history_runs(run_id,organization_id,nas_id,source_fingerprint,window_from,window_until,cursor_stop,cursor_id) VALUES ($1,$2,$3,$4,$5,$6,$5,0) ON CONFLICT DO NOTHING", q.RunID, q.OrganizationID, q.NASID, fingerprint, q.From, q.Until)
	if e != nil {
		return state, errors.New("history checkpoint create failed")
	}
	state, e = readHistoryState(ctx, tx, q, fingerprint)
	if e != nil {
		return HistoryState{}, e
	}
	if tx.Commit(ctx) != nil {
		return HistoryState{}, errors.New("history checkpoint not acknowledged; resume same run")
	}
	return state, nil
}
func readHistoryState(ctx context.Context, tx pgx.Tx, q HistoryRequest, fingerprint string) (HistoryState, error) {
	var state HistoryState
	var org int64
	var nas, fp string
	var from, until time.Time
	e := tx.QueryRow(ctx, "SELECT organization_id,nas_id::text,source_fingerprint,window_from,window_until,cursor_stop,cursor_id,complete,rows_scanned,evidence_inserted FROM telemetry.history_runs WHERE run_id=$1 FOR UPDATE", q.RunID).Scan(&org, &nas, &fp, &from, &until, &state.Cursor.Stop, &state.Cursor.ID, &state.Complete, &state.RowsScanned, &state.EvidenceInserted)
	if e != nil {
		return HistoryState{}, errors.New("history checkpoint unavailable")
	}
	if org != q.OrganizationID || nas != q.NASID || fp != fingerprint || !from.Equal(q.From) || !until.Equal(q.Until) {
		return HistoryState{}, errors.New("history run UUID belongs to a different scope, source or window")
	}
	return state, nil
}
func (p *Postgres) CommitHistoryPage(ctx context.Context, q HistoryRequest, fingerprint string, prior HistoryState, page []ClosedRow, complete bool) (HistoryState, error) {
	if q.validate(normalizedTime(time.Now())) != nil || prior.Complete || len(page) > MaxHistoryPage || (len(page) == 0 && !complete) {
		return prior, errors.New("invalid history page")
	}
	next := prior.Cursor
	hashes := make([]string, len(page))
	for i, row := range page {
		if !cursorAfter(row.Cursor, next) || row.Cursor.ID <= 0 || !row.Cursor.Stop.Equal(row.Evidence.StoppedAt) || row.Cursor.Stop.Before(q.From) || !row.Cursor.Stop.Before(q.Until) {
			return prior, errors.New("history page outside cursor bounds")
		}
		h, e := evidenceDigest(row.Evidence)
		if e != nil {
			return prior, e
		}
		hashes[i] = h
		next = row.Cursor
	}
	tx, e := p.pool.Begin(ctx)
	if e != nil {
		return prior, errors.New("history destination unavailable")
	}
	defer historyRollback(tx)
	current, e := readHistoryState(ctx, tx, q, fingerprint)
	if e != nil {
		return prior, e
	}
	if current.Complete || current.Cursor.ID != prior.Cursor.ID || !current.Cursor.Stop.Equal(prior.Cursor.Stop) || current.RowsScanned != prior.RowsScanned || current.EvidenceInserted != prior.EvidenceInserted {
		return prior, ErrHistoryAdvanced
	}
	var added int64
	// One bounded batch per page; unique evidence hashes make reread idempotent.
	if len(page) > 0 {
		batch := &pgx.Batch{}
		for i, row := range page {
			v := row.Evidence
			batch.Queue("INSERT INTO telemetry.closed_session_evidence(organization_id,nas_id,record_key,session_key,subscriber_key,evidence_sha256,started_at,stopped_at,updated_at,duration_seconds,download_bytes,upload_bytes,terminate_cause) VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13) ON CONFLICT DO NOTHING", q.OrganizationID, q.NASID, v.RecordKey, v.SessionKey, v.SubscriberKey, hashes[i], v.StartedAt, v.StoppedAt, v.UpdatedAt, v.DurationSeconds, v.DownloadBytes, v.UploadBytes, v.Cause)
		}
		results := tx.SendBatch(ctx, batch)
		for range page {
			tag, err := results.Exec()
			if err != nil {
				_ = results.Close()
				return prior, errors.New("history evidence insert failed")
			}
			added += tag.RowsAffected()
		}
		if results.Close() != nil {
			return prior, errors.New("history evidence batch failed")
		}
	}
	tag, e := tx.Exec(ctx, "UPDATE telemetry.history_runs SET cursor_stop=$2,cursor_id=$3,complete=$4,rows_scanned=rows_scanned+$5,evidence_inserted=evidence_inserted+$6,updated_at=clock_timestamp() WHERE run_id=$1", q.RunID, next.Stop, next.ID, complete, len(page), added)
	if e != nil || tag.RowsAffected() != 1 {
		return prior, errors.New("history checkpoint update failed")
	}
	if tx.Commit(ctx) != nil {
		return prior, errors.New("history commit not acknowledged; resume same run")
	}
	return HistoryState{Cursor: next, Complete: complete, RowsScanned: prior.RowsScanned + int64(len(page)), EvidenceInserted: prior.EvidenceInserted + added}, nil
}
