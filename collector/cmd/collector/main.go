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
	historyRun := flag.String("history-run", "", "closed accounting scan run UUID; reuse to resume")
	historyNAS := flag.String("history-nas", "", "configured RADIUS NAS UUID")
	historyFrom := flag.String("history-from", "", "inclusive RFC3339 stop window start")
	historyUntil := flag.String("history-until", "", "exclusive RFC3339 stop window end")
	historyPages := flag.Int("history-max-pages", 1, "maximum closed accounting pages per invocation (1-20)")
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
	if *historyRun != "" || *historyNAS != "" || *historyFrom != "" || *historyUntil != "" {
		if !*allow || *once || *historyRun == "" || *historyNAS == "" || *historyFrom == "" || *historyUntil == "" {
			log.Print("history requires explicit read approval, run, NAS and full stop window; do not combine with -once")
			return 1
		}
		from, e1 := time.Parse(time.RFC3339Nano, *historyFrom)
		until, e2 := time.Parse(time.RFC3339Nano, *historyUntil)
		var stream telemetry.Stream
		for _, t := range cfg.Targets {
			if t.NASID == *historyNAS && t.Radius != nil {
				stream = t.Stream
				break
			}
		}
		if e1 != nil || e2 != nil || stream.OrganizationID == 0 {
			log.Print("invalid history time window or NAS")
			return 1
		}
		state, e := readers.SyncHistory(ctx, db, telemetry.HistoryRequest{Stream: stream, RunID: *historyRun, From: from, Until: until}, telemetry.MaxHistoryPage, *historyPages, time.Duration(cfg.PollTimeoutMS)*time.Millisecond)
		log.Printf("history_scanned=%d history_inserted=%d history_complete=%t failed=%t", state.RowsScanned, state.EvidenceInserted, state.Complete, e != nil)
		if e != nil {
			log.Print(e)
			return 1
		}
		if !state.Complete {
			return 2
		}
		return 0
	}
	spool, err := telemetry.OpenSpool(cfg.SpoolDir, cfg.SpoolMaxBytes, cfg.SpoolMaxFiles)
	if err != nil {
		log.Print("private spool unavailable")
		return 1
	}
	defer spool.Close()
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
