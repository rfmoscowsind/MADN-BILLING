package collector

import (
	"context"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/jackc/pgx/v5/pgxpool"
)

func TestGlobalStoreIntegration(t *testing.T) {
	dsn := os.Getenv("MADN_TEST_TELEMETRY_DSN")
	if dsn == "" {
		t.Skip("explicit isolated Timescale test DSN required")
	}
	cfg, err := pgxpool.ParseConfig(dsn)
	if err != nil || cfg.ConnConfig.Database != "madn_global_qa" || !strings.HasPrefix(cfg.ConnConfig.Host, "/dev/shm/") {
		t.Fatal("refuse non-scratch database")
	}
	ctx := context.Background()
	db, err := OpenStore(ctx, dsn)
	if err != nil {
		t.Fatal(err)
	}
	defer db.Close()
	if err = db.Migrate(ctx); err != nil {
		t.Fatal(err)
	}
	if err = db.Migrate(ctx); err != nil {
		t.Fatal(err)
	}
	at := time.Now().UTC().Truncate(time.Microsecond)
	serial := "DEMO12340001"
	rx := -19.2
	uptime := int64(93)
	if err = db.InsertOLT(ctx, []OLTSample{{At: at, OLTID: "demo", Vendor: "Global/VSOL", PON: 1, ONU: 2, Serial: &serial, Status: "online", Quality: "ok", Details: map[string]string{"clock_quality": "unverified", "last_register_raw": "1970:01:01 08:00:00"}, RXONU: &rx, UptimeSeconds: &uptime, OpticalAt: &at}}); err != nil {
		t.Fatal(err)
	}
	if err = db.InsertACS(ctx, []ACSSample{{At: at, Serial: serial, PPPoECandidates: []PPPoEEvidence{{Username: "demo-user", Parameter: "Device.PPP.Interface.1.Username", ObservedAt: &at}}}}); err != nil {
		t.Fatal(err)
	}
	var raw, quality, user string
	var seconds int64
	var optical time.Time
	if err = db.pool.QueryRow(ctx, "SELECT details->>'last_register_raw',details->>'clock_quality',uptime_seconds,optical_sampled_at FROM olt_samples WHERE olt_id='demo' AND sampled_at=$1", at).Scan(&raw, &quality, &seconds, &optical); err != nil {
		t.Fatal(err)
	}
	if raw != "1970:01:01 08:00:00" || quality != "unverified" || seconds != uptime || !optical.Equal(at) {
		t.Fatal("metadata roundtrip mismatch")
	}
	if err = db.pool.QueryRow(ctx, "SELECT pppoe_candidates->0->>'username' FROM acs_samples WHERE serial=$1 AND sampled_at=$2", serial, at).Scan(&user); err != nil || user != "demo-user" {
		t.Fatalf("candidate roundtrip: %q %v", user, err)
	}
}
