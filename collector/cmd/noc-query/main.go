package main

import (
	"context"
	"fmt"
	"os"

	"github.com/rfmoscowsind/MADN-BILLING/collector/internal/telemetry"
)

func main() {
	// No command-line identity or DSN parameters: neither belongs in argv.
	if len(os.Args) != 1 {
		fmt.Fprintln(os.Stderr, "NOC query unavailable")
		os.Exit(1)
	}
	if err := telemetry.RunNOCBridge(context.Background(), os.Stdin, os.Stdout,
		os.Getenv("MADN_NOC_DSN"), os.Getenv("MADN_TELEMETRY_ID_KEY")); err != nil {
		// Never forward internal errors, connection strings or stdin to stderr.
		fmt.Fprintln(os.Stderr, "NOC query unavailable")
		os.Exit(1)
	}
}
