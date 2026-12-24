package telemetry

import (
	"context"
	"errors"
	"net/netip"
	"os"
	"strings"
	"time"

	"github.com/jackc/pgx/v5"
)

// Source reader has no business or AAA write capability. Configure a dedicated
// SELECT-only account limited to the accounting columns and authorized NAS.
type RadiusReader struct {
	cfg              *pgx.ConnConfig
	address          string
	key              []byte
	countersVerified bool
}

func secureSourceConn(c *pgx.ConnConfig) bool {
	if c.Database == "" || c.Database == "madn_telemetry" || c.Database == "madn_telemetry_test" || c.Database == "madn_test" {
		return false
	}
	if !strings.HasPrefix(c.Host, "/") && (c.TLSConfig == nil || c.TLSConfig.InsecureSkipVerify) {
		return false
	}
	for _, f := range c.Fallbacks {
		if !strings.HasPrefix(f.Host, "/") && (f.TLSConfig == nil || f.TLSConfig.InsecureSkipVerify) {
			return false
		}
	}
	return true
}
func NewRadiusReader(c RadiusTarget, key []byte) (*RadiusReader, error) {
	ip, e := netip.ParseAddr(c.NASAddress)
	if e != nil || !ip.Is4() || ip.IsUnspecified() || ip.IsMulticast() || len(key) != 32 || !envPattern.MatchString(c.DSNEnv) {
		return nil, errors.New("invalid RADIUS source scope")
	}
	dsn := os.Getenv(c.DSNEnv)
	if dsn == "" {
		return nil, errors.New("RADIUS source DSN unavailable")
	}
	cfg, e := pgx.ParseConfig(dsn)
	if e != nil || !secureSourceConn(cfg) {
		return nil, errors.New("invalid or insecure RADIUS source connection")
	}
	cfg.ConnectTimeout = 5 * time.Second
	return &RadiusReader{cfg: cfg, address: ip.String(), key: append([]byte(nil), key...), countersVerified: c.CountersVerified}, nil
}

func (r *RadiusReader) Poll(ctx context.Context, t Target) (Observation, error) {
	conn, e := pgx.ConnectConfig(ctx, r.cfg.Copy())
	if e != nil {
		return Observation{}, errors.New("RADIUS accounting unavailable")
	}
	defer func() {
		c, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		_ = conn.Close(c)
	}()
	tx, e := conn.BeginTx(ctx, pgx.TxOptions{AccessMode: pgx.ReadOnly})
	if e != nil {
		return Observation{}, errors.New("RADIUS read transaction unavailable")
	}
	defer func() {
		c, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		_ = tx.Rollback(c)
	}()
	// Only open accounting records, never infer that open means online.
	// LIMIT+1 detects truncation; parameterized exact NAS scope; no credentials.
	rows, e := tx.Query(ctx, "SELECT CASE WHEN octet_length(acctuniqueid)<=512 THEN acctuniqueid END, CASE WHEN octet_length(username)<=512 THEN username END, acctstarttime, acctupdatetime, acctsessiontime, acctinputoctets, acctoutputoctets FROM public.radacct WHERE nasipaddress=$1::inet AND acctstoptime IS NULL ORDER BY acctuniqueid LIMIT $2", r.address, MaxSessions+1)
	if e != nil {
		return Observation{}, errors.New("RADIUS accounting query failed")
	}
	defer rows.Close()
	o := Observation{ObservedAt: normalizedTime(time.Now()), State: "complete"}
	seen := map[string]bool{}
	n := 0
	for rows.Next() {
		n++
		if n > MaxSessions {
			return Observation{}, errors.New("RADIUS accounting result exceeds limit")
		}
		var id, user *string
		var start, updated *time.Time
		var uptime, input, output *int64
		if rows.Scan(&id, &user, &start, &updated, &uptime, &input, &output) != nil {
			return Observation{}, errors.New("RADIUS accounting row invalid")
		}
		if id == nil || user == nil || !validIdentity(*id) || !validIdentity(*user) || start == nil || start.Year() < 2000 || start.After(o.ObservedAt) {
			o.State = "partial"
			o.Reason = "incomplete"
			continue
		}
		startAt := normalizedTime(*start)
		s := Session{SessionKey: opaque(r.key, t.Stream, "radius-session", *id, *user, startAt.Format(time.RFC3339Nano)), SubscriberKey: opaque(r.key, t.Stream, "subscriber", *user), StartedAt: &startAt}
		if seen[s.SessionKey] {
			return Observation{}, errors.New("duplicate RADIUS accounting session")
		}
		seen[s.SessionKey] = true
		if updated != nil && !updated.Before(startAt) && !updated.After(o.ObservedAt) {
			sampleAt := normalizedTime(*updated)
			s.SampledAt = &sampleAt
			s.UptimeSeconds = positiveOrNil(uptime)
			// NAS received=input (subscriber upload); NAS sent=output (download).
			if r.countersVerified {
				s.UploadBytes = positiveOrNil(input)
				s.DownloadBytes = positiveOrNil(output)
			}
		}
		o.Sessions = append(o.Sessions, s)
	}
	if rows.Err() != nil {
		return Observation{}, errors.New("RADIUS accounting result incomplete")
	}
	rows.Close()
	if tx.Commit(ctx) != nil {
		return Observation{}, errors.New("RADIUS read transaction failed")
	}
	return o, nil
}
