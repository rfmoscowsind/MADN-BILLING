package telemetry

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// Readers are opt-in, read-only adapters. Credentials and identity key live
// outside the public repository. Opaque keys are not verified service IDs.
type RouterTarget struct {
	Origin           string `json:"origin"`
	UsernameEnv      string `json:"username_env"`
	PasswordEnv      string `json:"password_env"`
	CAFile           string `json:"ca_file,omitempty"`
	CountersVerified bool   `json:"counters_verified"`
}
type RadiusTarget struct {
	DSNEnv           string `json:"dsn_env"`
	NASAddress       string `json:"nas_address"`
	CountersVerified bool   `json:"counters_verified"`
}

var envPattern = regexp.MustCompile("^[A-Z_][A-Z0-9_]{0,127}$")

type Readers struct {
	key     []byte
	router  map[string]*RouterReader
	radius  map[string]*RadiusReader
	streams map[string]Stream
}

func NewReaders(c Config, allow bool) (*Readers, error) {
	if err := c.Validate(); err != nil {
		return nil, err
	}
	r := &Readers{router: map[string]*RouterReader{}, radius: map[string]*RadiusReader{}, streams: map[string]Stream{}}
	for _, t := range c.Targets {
		r.streams[t.NASID] = t.Stream
		if t.Router == nil && t.Radius == nil {
			continue
		}
		if !allow {
			r.Close()
			return nil, errors.New("live readers require explicit -allow-live-read")
		}
		if len(r.key) == 0 {
			key, e := base64.StdEncoding.DecodeString(os.Getenv("MADN_TELEMETRY_ID_KEY"))
			if e != nil || len(key) != 32 {
				return nil, errors.New("32-byte base64 telemetry identity key required")
			}
			r.key = key
		}
		if t.Router != nil {
			a, e := NewRouterReader(*t.Router, r.key)
			if e != nil {
				r.Close()
				return nil, e
			}
			r.router[t.NASID] = a
		} else {
			a, e := NewRadiusReader(*t.Radius, r.key)
			if e != nil {
				r.Close()
				return nil, e
			}
			r.radius[t.NASID] = a
		}
	}
	return r, nil
}
func (r *Readers) Close() {
	for _, a := range r.router {
		a.client.CloseIdleConnections()
	}
}
func (r *Readers) Poll(ctx context.Context, t Target) (Observation, error) {
	if stream, configured := r.streams[t.NASID]; !configured || stream != t.Stream {
		return Observation{}, errors.New("poll stream mismatch")
	}
	if t.Router != nil {
		if a := r.router[t.NASID]; a != nil {
			return a.Poll(ctx, t)
		}
	}
	if t.Radius != nil {
		if a := r.radius[t.NASID]; a != nil {
			return a.Poll(ctx, t)
		}
	}
	if t.Fixture != "" {
		return FixtureAdapter{}.Poll(ctx, t)
	}
	return Observation{}, errors.New("reader not configured")
}
func opaque(key []byte, stream Stream, kind string, values ...string) string {
	// JSON array avoids delimiter collisions; source/NAS/org prevent cross-scope joins.
	parts := []string{strconv.FormatInt(stream.OrganizationID, 10), stream.NASID, stream.Source, kind}
	parts = append(parts, values...)
	b, _ := json.Marshal(parts)
	m := hmac.New(sha256.New, key)
	m.Write(b)
	return hex.EncodeToString(m.Sum(nil))
}
func validIdentity(s string) bool {
	return strings.TrimSpace(s) != "" && len(s) <= 512 && !strings.ContainsAny(s, "\x00\r\n")
}
func unsigned(s string) *int64 {
	if s == "" {
		return nil
	}
	for _, c := range s {
		if c < '0' || c > '9' {
			return nil
		}
	}
	n, e := strconv.ParseInt(s, 10, 64)
	if e != nil {
		return nil
	}
	return &n
}
func positiveOrNil(n *int64) *int64 {
	if n == nil || *n < 0 {
		return nil
	}
	return n
}
func normalizedTime(t time.Time) time.Time { return t.UTC().Truncate(time.Microsecond) }
