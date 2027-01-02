package collector

import (
	"context"
	"embed"
	"errors"
	"time"

	"github.com/jackc/pgx/v5"
	"github.com/jackc/pgx/v5/pgconn"
	"github.com/jackc/pgx/v5/pgxpool"
)

//go:embed schema.sql
var schemaFS embed.FS

type Store struct {
	pool *pgxpool.Pool
}

type TrafficSample struct {
	At               time.Time
	SourceKey        string
	Identity         string
	Method           string
	SourceID         string
	Target           *string
	TxBytes          int64
	RxBytes          int64
	TxBPS            *int64
	RxBPS            *int64
	TxDelta          *int64
	RxDelta          *int64
	UptimeSeconds    *int64
	Online           *bool
	DisconnectReason *string
	Quality          string
}

type OLTSample struct {
	At            time.Time
	OLTID         string
	Vendor        string
	PON           int
	ONU           int
	Serial        *string
	Status        string
	RawStatus     *string
	RXONU         *float64
	TXONU         *float64
	RXOLT         *float64
	Reason        *string
	Details       map[string]string
	UptimeSeconds *int64
	OpticalAt     *time.Time
	Quality       string
}

type ACSSample struct {
	At              time.Time
	Serial          string
	ProductClass    *string
	Manufacturer    *string
	LastInform      *time.Time
	PPPoECandidates []PPPoEEvidence
}

func OpenStore(ctx context.Context, dsn string) (*Store, error) {
	pool, err := pgxpool.New(ctx, dsn)
	if err != nil {
		return nil, err
	}
	if err := pool.Ping(ctx); err != nil {
		pool.Close()
		return nil, err
	}
	return &Store{pool: pool}, nil
}

func (s *Store) Close() { s.pool.Close() }

func (s *Store) Migrate(ctx context.Context) error {
	schema, err := schemaFS.ReadFile("schema.sql")
	if err != nil {
		return err
	}
	_, err = s.pool.Exec(ctx, string(schema))
	return err
}

func (s *Store) Settings(ctx context.Context) (map[string]time.Duration, error) {
	rows, err := s.pool.Query(ctx, `SELECT name, interval_seconds FROM collector_settings`)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	out := map[string]time.Duration{}
	for rows.Next() {
		var name string
		var seconds int
		if err := rows.Scan(&name, &seconds); err != nil {
			return nil, err
		}
		if seconds < 5 || seconds > 3600 {
			continue
		}
		out[name] = time.Duration(seconds) * time.Second
	}
	return out, rows.Err()
}

func (s *Store) PreviousTraffic(ctx context.Context, keys []string) (map[string]TrafficSample, error) {
	out := map[string]TrafficSample{}
	if len(keys) == 0 {
		return out, nil
	}
	rows, err := s.pool.Query(ctx, `
		SELECT DISTINCT ON (source_key) source_key, source_id, tx_bytes, rx_bytes, sampled_at
		FROM traffic_samples WHERE source_key = ANY($1)
		ORDER BY source_key, sampled_at DESC`, keys)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	for rows.Next() {
		var key string
		var sample TrafficSample
		if err := rows.Scan(&key, &sample.SourceID, &sample.TxBytes, &sample.RxBytes, &sample.At); err != nil {
			return nil, err
		}
		out[key] = sample
	}
	return out, rows.Err()
}

func (s *Store) InsertTraffic(ctx context.Context, samples []TrafficSample) error {
	if len(samples) == 0 {
		return nil
	}
	rows := make([][]any, 0, len(samples))
	for _, x := range samples {
		rows = append(rows, []any{x.At, x.SourceKey, x.Identity, x.Method, x.SourceID, x.Target,
			x.TxBytes, x.RxBytes, x.TxBPS, x.RxBPS, x.TxDelta, x.RxDelta, x.UptimeSeconds,
			x.Online, x.DisconnectReason, x.Quality})
	}
	_, err := s.pool.CopyFrom(ctx, pgx.Identifier{"traffic_samples"}, []string{
		"sampled_at", "source_key", "identity", "method", "source_id", "target", "tx_bytes", "rx_bytes",
		"tx_bps", "rx_bps", "tx_delta", "rx_delta", "uptime_seconds", "online", "disconnect_reason", "quality",
	}, pgx.CopyFromRows(rows))
	return err
}

func (s *Store) InsertOLT(ctx context.Context, samples []OLTSample) error {
	if len(samples) == 0 {
		return nil
	}
	rows := make([][]any, 0, len(samples))
	for _, x := range samples {
		rows = append(rows, []any{x.At, x.OLTID, x.Vendor, x.PON, x.ONU, x.Serial, x.Status,
			x.RawStatus, x.RXONU, x.TXONU, x.RXOLT, x.Reason, x.Quality, x.Details, x.UptimeSeconds, x.OpticalAt})
	}
	_, err := s.pool.CopyFrom(ctx, pgx.Identifier{"olt_samples"}, []string{
		"sampled_at", "olt_id", "vendor", "pon_id", "onu_id", "serial", "status", "raw_status",
		"rx_onu_dbm", "tx_onu_dbm", "rx_olt_dbm", "reason", "quality", "details", "uptime_seconds", "optical_sampled_at",
	}, pgx.CopyFromRows(rows))
	return err
}

func (s *Store) InsertACS(ctx context.Context, samples []ACSSample) error {
	if len(samples) == 0 {
		return nil
	}
	rows := make([][]any, 0, len(samples))
	for _, x := range samples {
		rows = append(rows, []any{x.At, x.Serial, x.ProductClass, x.Manufacturer, x.LastInform, "ok", x.PPPoECandidates})
	}
	_, err := s.pool.CopyFrom(ctx, pgx.Identifier{"acs_samples"}, []string{
		"sampled_at", "serial", "product_class", "manufacturer", "last_inform", "quality", "pppoe_candidates",
	}, pgx.CopyFromRows(rows))
	return err
}

func (s *Store) RecordStatus(ctx context.Context, name string, count int, duration time.Duration, err error) error {
	var code any
	if err != nil {
		code = errorCode(err)
	}
	_, dbErr := s.pool.Exec(ctx, `
		INSERT INTO collector_status (name, last_attempt_at, last_success_at, row_count, last_error_code, duration_ms)
		VALUES ($1, now(), CASE WHEN $2::text IS NULL THEN now() ELSE NULL END, $3, $2, $4)
		ON CONFLICT (name) DO UPDATE SET
			last_attempt_at = EXCLUDED.last_attempt_at,
			last_success_at = CASE WHEN EXCLUDED.last_error_code IS NULL THEN EXCLUDED.last_attempt_at ELSE collector_status.last_success_at END,
			row_count = EXCLUDED.row_count,
			last_error_code = EXCLUDED.last_error_code,
			duration_ms = EXCLUDED.duration_ms`, name, code, count, duration.Milliseconds())
	return dbErr
}

func errorCode(err error) string {
	if err == nil {
		return ""
	}
	var pe *pgconn.PgError
	if errors.As(err, &pe) {
		return "database_error"
	}
	return "source_unavailable"
}
