package collector

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"math"
	"sync"
	"time"
)

type Collector struct {
	cfg               Config
	store             *Store
	logger            *slog.Logger
	globalLastOptical time.Time
	globalOptics      map[[2]int]OLTSample
}

func New(cfg Config, store *Store, logger *slog.Logger) *Collector {
	return &Collector{cfg: cfg, store: store, logger: logger}
}

func (c *Collector) CollectOnce(ctx context.Context) error {
	var wg sync.WaitGroup
	errs := make(chan error, 4)
	for _, source := range []string{"routeros", "acs", "olt_global", "olt_hsgq"} {
		source := source
		if !c.configured(source) {
			continue
		}
		wg.Add(1)
		go func() {
			defer wg.Done()
			if err := c.runSource(ctx, source); err != nil {
				errs <- fmt.Errorf("%s: %w", source, err)
			}
		}()
	}
	wg.Wait()
	close(errs)
	var collected []error
	for err := range errs {
		collected = append(collected, err)
	}
	return errors.Join(collected...)
}

func (c *Collector) Run(ctx context.Context) error {
	next := map[string]time.Time{}
	intervals := map[string]time.Duration{}
	running := map[string]bool{}
	done := make(chan string, 4)
	settingsUpdates := make(chan map[string]time.Duration, 1)
	go func() {
		for {
			loadCtx, cancel := context.WithTimeout(ctx, 5*time.Second)
			updated, err := c.store.Settings(loadCtx)
			cancel()
			if err != nil {
				c.logger.Error("collector settings unavailable", "error", err.Error())
			} else {
				select {
				case settingsUpdates <- updated:
				default:
				}
			}
			timer := time.NewTimer(10 * time.Second)
			select {
			case <-ctx.Done():
				timer.Stop()
				return
			case <-timer.C:
			}
		}
	}()
	ticker := time.NewTicker(250 * time.Millisecond)
	defer ticker.Stop()
	for {
		select {
		case <-ctx.Done():
			return ctx.Err()
		case updated := <-settingsUpdates:
			intervals = updated
		case source := <-done:
			running[source] = false
		case now := <-ticker.C:
			for _, source := range []string{"routeros", "acs", "olt_global", "olt_hsgq"} {
				if !c.configured(source) || running[source] || now.Before(next[source]) {
					continue
				}
				interval := intervals[source]
				if interval < 5*time.Second || interval > time.Hour {
					interval = defaultInterval(source)
				}
				next[source] = now.Add(interval)
				running[source] = true
				go func() {
					c.collect(ctx, source)
					done <- source
				}()
			}
		}
	}
}

func (c *Collector) configured(source string) bool {
	switch source {
	case "routeros":
		return c.cfg.RouterAddress != ""
	case "acs":
		return c.cfg.ACSURL != ""
	case "olt_global":
		return c.cfg.GlobalURL != ""
	case "olt_hsgq":
		return c.cfg.HSGQAddress != ""
	default:
		return false
	}
}

func defaultInterval(source string) time.Duration {
	switch source {
	case "routeros":
		return 10 * time.Second
	case "acs", "olt_global":
		return 60 * time.Second
	default:
		return 5 * time.Minute
	}
}

func (c *Collector) collect(parent context.Context, source string) {
	timeout := 45 * time.Second
	if source == "routeros" {
		timeout = 10 * time.Second
	}
	ctx, cancel := context.WithTimeout(parent, timeout)
	defer cancel()
	_ = c.runSource(ctx, source)
}

func (c *Collector) runSource(ctx context.Context, source string) error {
	started := time.Now()
	var count int
	var err error
	switch source {
	case "routeros":
		count, err = c.collectRouter(ctx)
	case "acs":
		count, err = c.collectACS(ctx)
	case "olt_global":
		count, err = c.collectGlobal(ctx)
	case "olt_hsgq":
		count, err = c.collectHSGQ(ctx)
	}
	statusCtx, statusCancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer statusCancel()
	if dbErr := c.store.RecordStatus(statusCtx, source, count, time.Since(started), err); dbErr != nil {
		c.logger.Error("collector status write failed", "source", source, "error", dbErr.Error())
	}
	if err != nil {
		c.logger.Warn("collector source failed", "source", source, "error", err.Error())
		return err
	}
	c.logger.Info("collector source complete", "source", source, "rows", count, "duration_ms", time.Since(started).Milliseconds())
	return nil
}

func (c *Collector) collectRouter(ctx context.Context) (int, error) {
	observations, err := readRouterQueues(ctx, c.cfg.RouterAddress, c.cfg.RouterUser, c.cfg.RouterPass)
	if err != nil {
		return 0, err
	}
	keys := make([]string, 0, len(observations))
	for _, item := range observations {
		keys = append(keys, "router:"+item.SourceKey)
	}
	previous, err := c.store.PreviousTraffic(ctx, keys)
	if err != nil {
		return 0, err
	}
	now := time.Now().UTC()
	samples := make([]TrafficSample, 0, len(observations))
	for _, item := range observations {
		key := "router:" + item.SourceKey
		sample := TrafficSample{
			At: now, SourceKey: key, Identity: item.Identity, Method: item.Method, SourceID: item.SourceID,
			Target: item.Target, TxBytes: item.TxBytes, RxBytes: item.RxBytes,
			UptimeSeconds: item.UptimeSeconds, Online: item.Online, Quality: "ok",
		}
		if last, ok := previous[key]; ok && now.After(last.At) && item.TxBytes >= last.TxBytes && item.RxBytes >= last.RxBytes {
			seconds := now.Sub(last.At).Seconds()
			txDelta, rxDelta := item.TxBytes-last.TxBytes, item.RxBytes-last.RxBytes
			sample.TxDelta, sample.RxDelta = &txDelta, &rxDelta
			txBPS := int64(math.Round(float64(txDelta) * 8 / seconds))
			rxBPS := int64(math.Round(float64(rxDelta) * 8 / seconds))
			sample.TxBPS, sample.RxBPS = &txBPS, &rxBPS
		} else if last, ok := previous[key]; ok && (item.TxBytes < last.TxBytes || item.RxBytes < last.RxBytes) {
			sample.Quality = "counter_reset"
		}
		samples = append(samples, sample)
	}
	return len(samples), c.store.InsertTraffic(ctx, samples)
}

func (c *Collector) collectACS(ctx context.Context) (int, error) {
	samples, err := readACS(ctx, c.cfg)
	if err != nil {
		return 0, err
	}
	return len(samples), c.store.InsertACS(ctx, samples)
}

func (c *Collector) collectGlobal(ctx context.Context) (int, error) {
	withOptical := time.Since(c.globalLastOptical) >= 5*time.Minute
	samples, err := readGlobal(ctx, c.cfg, withOptical)
	if err != nil {
		c.globalOptics = nil
		c.globalLastOptical = time.Time{}
		return 0, err
	}
	if c.globalOptics == nil {
		c.globalOptics = map[[2]int]OLTSample{}
	}
	// Cache only while the same serial is continuously observed online.
	// The real optical timestamp travels with the cached value; history deduplicates it.
	c.globalOptics = reuseGlobalOptics(samples, c.globalOptics, withOptical)
	if err := c.store.InsertOLT(ctx, samples); err != nil {
		c.globalOptics = nil
		c.globalLastOptical = time.Time{}
		return 0, err
	}
	if withOptical {
		c.globalLastOptical = time.Now()
	}
	return len(samples), nil
}

func reuseGlobalOptics(samples []OLTSample, previous map[[2]int]OLTSample, withOptical bool) map[[2]int]OLTSample {
	next := map[[2]int]OLTSample{}
	for i := range samples {
		s := &samples[i]
		if s.Status != "online" || s.Serial == nil || *s.Serial == "" {
			continue
		}
		key := [2]int{s.PON, s.ONU}
		if !withOptical {
			p, ok := previous[key]
			if ok && p.Serial != nil && *p.Serial == *s.Serial && p.OpticalAt != nil &&
				!p.OpticalAt.After(s.At) && s.At.Sub(*p.OpticalAt) <= 10*time.Minute {
				s.RXONU, s.TXONU, s.RXOLT, s.OpticalAt = p.RXONU, p.TXONU, p.RXOLT, p.OpticalAt
			}
		}
		if s.OpticalAt != nil {
			next[key] = *s
		}
	}
	return next
}

func (c *Collector) collectHSGQ(ctx context.Context) (int, error) {
	samples, err := readHSGQ(ctx, c.cfg)
	if err != nil {
		return 0, err
	}
	return len(samples), c.store.InsertOLT(ctx, samples)
}
