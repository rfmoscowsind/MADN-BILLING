package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"time"

	"github.com/rfmoscowsind/MADN-BILLING/collector/internal/telemetry"
)

func main() {
	path := flag.String("config", "", "private retention configuration JSON")
	dayValue := flag.String("day", "", "completed UTC day YYYY-MM-DD")
	flag.Parse()
	if err := run(*path, *dayValue); err != nil {
		fmt.Fprintln(os.Stderr, "Telemetry maintenance did not complete; inspect private configuration and release gates.")
		os.Exit(1)
	}
}
func run(path, dayValue string) error {
	info, e := os.Lstat(path)
	if e != nil || !info.Mode().IsRegular() || info.Mode().Perm()&0077 != 0 || info.Size() > 8192 {
		return fmt.Errorf("private configuration required")
	}
	f, e := os.Open(path)
	if e != nil {
		return e
	}
	defer f.Close()
	var c telemetry.RetentionConfig
	if e = telemetry.Decode(f, 8192, &c); e != nil {
		return e
	}
	day, e := time.Parse("2006-01-02", dayValue)
	if e != nil {
		return e
	}
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Minute)
	defer cancel()
	out, e := telemetry.MaintainRetentionDay(ctx, os.Getenv("MADN_TELEMETRY_MAINTENANCE_DSN"), os.Getenv("MADN_TELEMETRY_RESTORE_DSN"), c, day)
	if e != nil {
		return e
	}
	return json.NewEncoder(os.Stdout).Encode(out)
}
