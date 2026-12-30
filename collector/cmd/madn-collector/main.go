package main

import (
	"context"
	"flag"
	"fmt"
	"log/slog"
	"os"
	"time"

	"github.com/rfmoscowsind/MADN-BILLING/collector/internal/collector"
)

func main() {
	once := flag.Bool("once", false, "collect one batch from each configured source and exit")
	migrate := flag.Bool("migrate", false, "apply the telemetry schema and retention policies")
	flag.Parse()

	logger := slog.New(slog.NewJSONHandler(os.Stdout, &slog.HandlerOptions{Level: slog.LevelInfo}))
	cfg, err := collector.LoadConfig()
	if err != nil {
		logger.Error("invalid collector configuration", "error", err.Error())
		os.Exit(2)
	}

	ctx, cancel := context.WithTimeout(context.Background(), 15*time.Second)
	store, err := collector.OpenStore(ctx, cfg.DSN)
	cancel()
	if err != nil {
		logger.Error("telemetry database unavailable", "error", err.Error())
		os.Exit(1)
	}
	defer store.Close()

	if *migrate {
		ctx, cancel := context.WithTimeout(context.Background(), 2*time.Minute)
		defer cancel()
		if err := store.Migrate(ctx); err != nil {
			logger.Error("schema migration failed", "error", err.Error())
			os.Exit(1)
		}
		logger.Info("telemetry schema ready")
		return
	}

	c := collector.New(cfg, store, logger)
	if *once {
		ctx, cancel := context.WithTimeout(context.Background(), 90*time.Second)
		defer cancel()
		if err := c.CollectOnce(ctx); err != nil {
			logger.Error("one-pass collection incomplete", "error", err.Error())
			os.Exit(1)
		}
		return
	}

	if err := c.Run(context.Background()); err != nil {
		logger.Error("collector stopped", "error", err.Error())
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}
