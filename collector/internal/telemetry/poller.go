package telemetry

import (
	"context"
	"errors"
	"math/rand/v2"
	"os"
	"sync"
	"time"
)

type Target struct {
	Stream
	Fixture     string        `json:"fixture,omitempty"`
	Router      *RouterTarget `json:"router,omitempty"`
	Radius      *RadiusTarget `json:"radius,omitempty"`
	FreshnessMS int64         `json:"freshness_ms"`
	MaxGapMS    int64         `json:"max_gap_ms"`
}
type Config struct {
	Targets        []Target `json:"targets"`
	Concurrency    int      `json:"concurrency"`
	IntervalMS     int64    `json:"interval_ms"`
	PollTimeoutMS  int64    `json:"poll_timeout_ms"`
	DrainTimeoutMS int64    `json:"drain_timeout_ms"`
	SpoolDir       string   `json:"spool_dir"`
	SpoolMaxBytes  int64    `json:"spool_max_bytes"`
	SpoolMaxFiles  int      `json:"spool_max_files"`
}

func (c Config) Validate() error {
	if len(c.Targets) < 1 || len(c.Targets) > 256 || c.Concurrency < 1 || c.Concurrency > 16 || c.IntervalMS < 1000 || c.IntervalMS > 3600000 || c.PollTimeoutMS < 10 || c.PollTimeoutMS > c.IntervalMS || c.DrainTimeoutMS < 10 || c.DrainTimeoutMS > 120000 || c.SpoolDir == "" || c.SpoolMaxBytes < MaxSnapshotBytes || c.SpoolMaxBytes > 2<<30 || c.SpoolMaxFiles < 1 || c.SpoolMaxFiles > 10000 {
		return errors.New("invalid configuration limits")
	}
	seen := map[string]bool{}
	for _, t := range c.Targets {
		if !uuidPattern.MatchString(t.NASID) || seen[t.NASID] || t.FreshnessMS < c.IntervalMS || t.MaxGapMS < c.IntervalMS {
			return errors.New("invalid or duplicate NAS target")
		}
		modes := 0
		if t.Fixture != "" {
			modes++
		}
		if t.Router != nil {
			modes++
			if t.Source != "routeros" {
				return errors.New("RouterOS source mismatch")
			}
		}
		if t.Radius != nil {
			modes++
			if t.Source != "radius" {
				return errors.New("RADIUS source mismatch")
			}
		}
		if modes != 1 {
			return errors.New("exactly one target reader required")
		}
		seen[t.NASID] = true
		if _, _, _, e := Canonical(Snapshot{Stream: t.Stream, Observation: Observation{ObservedAt: time.Now(), State: "complete"}, FreshnessMS: t.FreshnessMS, MaxGapMS: t.MaxGapMS}); e != nil {
			return e
		}
	}
	return nil
}

// One source per NAS per process; adapters must honor context and bound I/O.
type Adapter interface {
	Poll(context.Context, Target) (Observation, error)
}
type FixtureAdapter struct{}

func (FixtureAdapter) Poll(ctx context.Context, t Target) (Observation, error) {
	var o Observation
	fi, err := os.Lstat(t.Fixture)
	if err != nil || !fi.Mode().IsRegular() || fi.Size() > MaxSnapshotBytes {
		return o, errors.New("fixture unavailable")
	}
	f, err := os.Open(t.Fixture)
	if err != nil {
		return o, err
	}
	defer f.Close()
	err = Decode(f, MaxSnapshotBytes, &o)
	if ctx.Err() != nil {
		return o, ctx.Err()
	}
	return o, err
}

type CycleResult struct{ Queued, Replayed, PollErrors, NotPersisted int }

// Caller serializes cycles. Backpressure is visible, not silent data loss.
func RunCycle(ctx context.Context, c Config, adapter Adapter, spool *Spool, sink Sink) (CycleResult, error) {
	var result CycleResult
	if err := c.Validate(); err != nil {
		return result, err
	}
	drain := func() error {
		dctx, cancel := context.WithTimeout(ctx, time.Duration(c.DrainTimeoutMS)*time.Millisecond)
		defer cancel()
		n, e := spool.Drain(dctx, sink, 256)
		result.Replayed += n
		return e
	}
	priorErr := drain()
	if ctx.Err() != nil {
		return result, ctx.Err()
	}
	jobs := make(chan Target)
	var wg sync.WaitGroup
	var mu sync.Mutex
	var persistErr error
	for i := 0; i < c.Concurrency; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for t := range jobs {
				pctx, cancel := context.WithTimeout(ctx, time.Duration(c.PollTimeoutMS)*time.Millisecond)
				o, err := adapter.Poll(pctx, t)
				timeout := pctx.Err() != nil
				cancel()
				now := time.Now().UTC()
				p := Snapshot{Stream: t.Stream, Observation: o, FreshnessMS: t.FreshnessMS, MaxGapMS: t.MaxGapMS}
				reason := ""
				if timeout {
					reason = "timeout"
				} else if err != nil {
					reason = "unavailable"
				} else if o.ObservedAt.After(now.Add(5 * time.Second)) {
					reason = "invalid"
				} else if _, _, _, e := Canonical(p); e != nil {
					reason = "invalid"
				}
				if reason != "" {
					p.Observation = Observation{ObservedAt: now, State: "error", Reason: reason}
				}
				e := spool.Put(p)
				mu.Lock()
				if p.State != "complete" {
					result.PollErrors++
				}
				if e == nil {
					result.Queued++
				} else {
					result.NotPersisted++
					if persistErr == nil {
						persistErr = e
					}
				}
				mu.Unlock()
			}
		}()
	}
	for _, t := range c.Targets {
		select {
		case jobs <- t:
		case <-ctx.Done():
			close(jobs)
			wg.Wait()
			return result, ctx.Err()
		}
	}
	close(jobs)
	wg.Wait()
	afterErr := drain()
	if persistErr != nil {
		return result, persistErr
	}
	if afterErr != nil {
		return result, afterErr
	}
	return result, priorErr
}
func Delay(c Config, failures int) time.Duration {
	if failures > 3 {
		failures = 3
	}
	if failures < 0 {
		failures = 0
	}
	base := time.Duration(c.IntervalMS) * time.Millisecond * time.Duration(1<<failures)
	return base + time.Duration(rand.Int64N(int64(base/10)+1))
}
