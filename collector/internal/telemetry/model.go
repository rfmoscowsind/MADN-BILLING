package telemetry

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"regexp"
	"slices"
	"strings"
	"time"
)

const MaxSessions = 10000
const MaxSnapshotBytes = 4 << 20

var uuidPattern = regexp.MustCompile("^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$")
var keyPattern = regexp.MustCompile("^[A-Za-z0-9._:@-]{1,128}$")

type Stream struct {
	OrganizationID int64  `json:"organization_id"`
	NASID          string `json:"nas_id"`
	Source         string `json:"source"`
}
type Session struct {
	SessionKey    string     `json:"session_key"`
	SubscriberKey string     `json:"subscriber_key"`
	UptimeSeconds *int64     `json:"uptime_seconds"`
	DownloadBytes *int64     `json:"download_bytes"`
	UploadBytes   *int64     `json:"upload_bytes"`
	SampledAt     *time.Time `json:"sampled_at,omitempty"`
	StartedAt     *time.Time `json:"started_at,omitempty"`
}
type Observation struct {
	ObservedAt time.Time `json:"observed_at"`
	State      string    `json:"state"`
	Reason     string    `json:"reason"`
	Sessions   []Session `json:"sessions"`
}
type Snapshot struct {
	Stream
	Observation
	FreshnessMS int64 `json:"freshness_ms"`
	MaxGapMS    int64 `json:"max_gap_ms"`
}

func Decode(r io.Reader, limit int64, out any) error {
	b, err := io.ReadAll(io.LimitReader(r, limit+1))
	if err != nil || int64(len(b)) > limit {
		return errors.New("input unavailable or over limit")
	}
	d := json.NewDecoder(bytes.NewReader(b))
	d.DisallowUnknownFields()
	if d.Decode(out) != nil {
		return errors.New("invalid observation or configuration JSON")
	}
	if err := d.Decode(new(any)); err != io.EOF {
		return errors.New("trailing JSON")
	}
	return nil
}

// Stream scope comes from trusted configuration. Keys are opaque generations,
// not automatically a verified subscription. Counters are subscriber-relative.
func Canonical(s Snapshot) (Snapshot, []byte, string, error) {
	s.NASID = strings.ToLower(s.NASID)
	if s.OrganizationID <= 0 || !uuidPattern.MatchString(s.NASID) || (s.Source != "routeros" && s.Source != "radius") {
		return s, nil, "", errors.New("invalid stream")
	}
	if s.ObservedAt.IsZero() || s.ObservedAt.Year() < 2000 || s.ObservedAt.Year() > 9999 || s.FreshnessMS < 1000 || s.FreshnessMS > 86400000 || s.MaxGapMS < 1000 || s.MaxGapMS > 86400000 {
		return s, nil, "", errors.New("invalid observation time or policy")
	}
	s.ObservedAt = s.ObservedAt.UTC().Truncate(time.Microsecond)
	valid := s.State == "complete" && s.Reason == "" || s.State == "partial" && s.Reason == "incomplete" || s.State == "error" && (s.Reason == "timeout" || s.Reason == "unavailable" || s.Reason == "invalid")
	if !valid || len(s.Sessions) > MaxSessions || (s.State == "error" && len(s.Sessions) > 0) {
		return s, nil, "", errors.New("invalid observation quality or size")
	}
	s.Sessions = append([]Session{}, s.Sessions...)
	slices.SortFunc(s.Sessions, func(a, b Session) int { return strings.Compare(a.SessionKey, b.SessionKey) })
	for i, row := range s.Sessions {
		if !keyPattern.MatchString(row.SessionKey) || !keyPattern.MatchString(row.SubscriberKey) || (i > 0 && row.SessionKey == s.Sessions[i-1].SessionKey) {
			return s, nil, "", errors.New("invalid or duplicate session")
		}
		for _, timestamp := range []**time.Time{&s.Sessions[i].SampledAt, &s.Sessions[i].StartedAt} {
			if *timestamp != nil {
				t := normalizedTime(**timestamp)
				if t.Year() < 2000 || t.After(s.ObservedAt) {
					return s, nil, "", errors.New("invalid source timestamp")
				}
				*timestamp = &t
			}
		}
		if row.SampledAt != nil && row.StartedAt != nil && row.SampledAt.Before(*row.StartedAt) {
			return s, nil, "", errors.New("sample precedes session start")
		}
		for _, v := range []*int64{row.UptimeSeconds, row.DownloadBytes, row.UploadBytes} {
			if v != nil && *v < 0 {
				return s, nil, "", errors.New("negative counter")
			}
		}
	}
	data, err := json.Marshal(s)
	if err != nil || len(data) > MaxSnapshotBytes {
		return s, nil, "", errors.New("snapshot exceeds byte limit")
	}
	digest := sha256.Sum256(data)
	return s, data, hex.EncodeToString(digest[:]), nil
}
func Filename(s Snapshot, hash string) string {
	return s.ObservedAt.UTC().Format("20060102T150405.000000Z") + "-" + hash + ".json"
}
