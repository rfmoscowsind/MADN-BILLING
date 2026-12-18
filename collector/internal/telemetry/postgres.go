package telemetry

import (
	"context"
	"errors"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgtype"
	"github.com/jackc/pgx/v5/pgxpool"
)

type Postgres struct{ pool *pgxpool.Pool }

func OpenPostgres(ctx context.Context, dsn string) (*Postgres, error) {
	if dsn == "" {
		return nil, errors.New("dedicated telemetry DSN required")
	}
	cfg, err := pgxpool.ParseConfig(dsn)
	if err != nil {
		return nil, errors.New("invalid telemetry DSN")
	}
	c := cfg.ConnConfig
	if c.Database != "madn_telemetry" && c.Database != "madn_telemetry_test" {
		return nil, errors.New("refusing non-telemetry database")
	}
	// Local synthetic QA may use Unix sockets. Remote DB requires verified TLS.
	if !strings.HasPrefix(c.Host, "/") && (c.TLSConfig == nil || c.TLSConfig.InsecureSkipVerify) {
		return nil, errors.New("remote telemetry requires verified TLS")
	}
	for _, f := range c.Fallbacks {
		if !strings.HasPrefix(f.Host, "/") && (f.TLSConfig == nil || f.TLSConfig.InsecureSkipVerify) {
			return nil, errors.New("insecure telemetry fallback")
		}
	}
	cfg.MaxConns = 2
	cfg.MinConns = 0
	cfg.MinIdleConns = 0
	cfg.AfterConnect = func(ctx context.Context, conn *pgx.Conn) error {
		var version int
		if e := conn.QueryRow(ctx, "SELECT version FROM telemetry.schema_version WHERE singleton").Scan(&version); e != nil || version != 3 {
			return errors.New("telemetry schema not ready")
		}
		return nil
	}
	pool, err := pgxpool.NewWithConfig(ctx, cfg)
	if err != nil {
		return nil, errors.New("telemetry pool configuration failed")
	}
	return &Postgres{pool: pool}, nil
}
func (p *Postgres) Close() { p.pool.Close() }

func (p *Postgres) Ingest(ctx context.Context, snapshot Snapshot) error {
	s, _, digest, err := Canonical(snapshot)
	if err != nil {
		return err
	}
	var nas pgtype.UUID
	if err = nas.Scan(s.NASID); err != nil {
		return errors.New("invalid NAS UUID")
	}
	tx, err := p.pool.Begin(ctx)
	if err != nil {
		return errors.New("telemetry database unavailable")
	}
	defer func() {
		rctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		_ = tx.Rollback(rctx)
	}()
	args := []any{s.ObservedAt, s.OrganizationID, nas, s.Source}
	tag, err := tx.Exec(ctx, "INSERT INTO telemetry.polls (observed_at,organization_id,nas_id,source,state,reason,freshness_ms,max_gap_ms,payload_sha256,session_count) VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10) ON CONFLICT DO NOTHING",
		append(args, s.State, s.Reason, s.FreshnessMS, s.MaxGapMS, digest, len(s.Sessions))...)
	if err != nil {
		return errors.New("poll insert failed")
	}
	if tag.RowsAffected() == 0 {
		var existing string
		if err = tx.QueryRow(ctx, "SELECT payload_sha256 FROM telemetry.polls WHERE observed_at=$1 AND organization_id=$2 AND nas_id=$3 AND source=$4", args...).Scan(&existing); err != nil {
			return errors.New("poll replay lookup failed")
		}
		if existing != digest {
			return ErrConflict
		}
	} else if len(s.Sessions) > 0 {
		n, e := tx.CopyFrom(ctx, pgx.Identifier{"telemetry", "session_samples"}, []string{"observed_at", "organization_id", "nas_id", "source", "session_key", "subscriber_key", "uptime_seconds", "download_bytes", "upload_bytes", "sampled_at", "started_at"},
			pgx.CopyFromSlice(len(s.Sessions), func(i int) ([]any, error) {
				r := s.Sessions[i]
				return []any{s.ObservedAt, s.OrganizationID, nas, s.Source, r.SessionKey, r.SubscriberKey, r.UptimeSeconds, r.DownloadBytes, r.UploadBytes, r.SampledAt, r.StartedAt}, nil
			}))
		if e != nil || n != int64(len(s.Sessions)) {
			return errors.New("sample insert failed")
		}
	}
	if tx.Commit(ctx) != nil {
		return errors.New("telemetry commit not acknowledged; safe to replay")
	}
	return nil
}
