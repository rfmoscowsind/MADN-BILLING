package main

import (
	"context"
	"flag"
	"github.com/rfmoscowsind/MADN-BILLING/collector/internal/telemetry"
	"log"
	"os"
	"os/signal"
	"syscall"
	"time"
)

func run() int {
	path := flag.String("config", "", "private JSON configuration")
	once := flag.Bool("once", false, "run one bounded collection cycle")
	allow := flag.Bool("allow-live-read", false, "enable explicitly configured read-only device/accounting readers")
	flag.Parse()
	if *path == "" {
		log.Print("configuration required")
		return 1
	}
	f, err := os.Open(*path)
	if err != nil {
		log.Print("configuration unavailable")
		return 1
	}
	var cfg telemetry.Config
	err = telemetry.Decode(f, 1<<20, &cfg)
	f.Close()
	if err != nil || cfg.Validate() != nil {
		log.Print("invalid configuration")
		return 1
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	spool, err := telemetry.OpenSpool(cfg.SpoolDir, cfg.SpoolMaxBytes, cfg.SpoolMaxFiles)
	if err != nil {
		log.Print("private spool unavailable")
		return 1
	}
	defer spool.Close()
	db, err := telemetry.OpenPostgres(ctx, os.Getenv("MADN_TELEMETRY_DSN"))
	if err != nil {
		log.Print(err)
		return 1
	}
	defer db.Close()
	readers, err := telemetry.NewReaders(cfg, *allow)
	if err != nil {
		log.Print(err)
		return 1
	}
	defer readers.Close()
	failures := 0
	for {
		stats, err := telemetry.RunCycle(ctx, cfg, readers, spool, db)
		pending, size, spoolErr := spool.Pending()
		failed := err != nil || spoolErr != nil || stats.PollErrors > 0
		log.Printf("queued=%d acknowledged=%d poll_errors=%d not_persisted=%d pending=%d bytes=%d failed=%t", stats.Queued, stats.Replayed, stats.PollErrors, stats.NotPersisted, pending, size, failed)
		if *once {
			if failed {
				return 1
			}
			return 0
		}
		if ctx.Err() != nil {
			return 0
		}
		if failed {
			failures++
		} else {
			failures = 0
		}
		timer := time.NewTimer(telemetry.Delay(cfg, failures))
		select {
		case <-timer.C:
		case <-ctx.Done():
			timer.Stop()
			return 0
		}
	}
}
func main() { os.Exit(run()) }
