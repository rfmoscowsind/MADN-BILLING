package telemetry

import (
	"errors"
	"fmt"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"
)

// Scope is supplied by the trusted fixture producer, not inferred from an ONU index.
type OLTFixtureScope struct {
	OrganizationID int64  `json:"organization_id"`
	OLTID          string `json:"olt_id"`
	PON            int    `json:"pon"`
	ONU            int    `json:"onu"`
}

type OLTFixtureTarget struct {
	OLTFixtureScope
	Model    string
	Firmware string
	Serial   string
}

type OLTFixtureVarbind struct {
	OID   string `json:"oid"`
	Value string `json:"value"`
}

type OLTFixture struct {
	OLTFixtureScope
	Model      string              `json:"model"`
	Firmware   string              `json:"firmware"`
	ObservedAt *time.Time          `json:"observed_at"`
	Varbinds   []OLTFixtureVarbind `json:"varbinds"`
}

type OLTFixtureObservation struct {
	OLTFixtureScope
	Source         string     `json:"source"`
	Quality        string     `json:"quality"`
	ObservedAt     *time.Time `json:"observed_at"`
	Vendor         *string    `json:"vendor"`
	Model          *string    `json:"model"`
	Software       *string    `json:"software"`
	Status         *string    `json:"status"`
	StatusQuality  string     `json:"status_quality"`
	DistanceM      *float64   `json:"distance_m"`
	ONURxDBm       *float64   `json:"onu_rx_downstream_dbm"`
	ONUTxDBm       *float64   `json:"onu_tx_upstream_dbm"`
	OLTRxDBm       *float64   `json:"olt_rx_per_onu_dbm"`
	OpticalQuality string     `json:"optical_quality"`
}

// DecodeOLTFixture interprets candidate OID layouts only. No network transport,
// persistence, calibrated optics, or live status mapping is provided.
// shortcut: PON 1 candidate layouts only; expand after per-PON index verification.
func DecodeOLTFixture(target OLTFixtureTarget, sample OLTFixture, now time.Time, ttl time.Duration) (OLTFixtureObservation, error) {
	out := OLTFixtureObservation{OLTFixtureScope: target.OLTFixtureScope, Source: "fixture_only", Quality: "unknown", StatusQuality: "unverified", OpticalQuality: "unverified"}
	fail := func() (OLTFixtureObservation, error) {
		return OLTFixtureObservation{}, errors.New("invalid OLT fixture or scope")
	}
	if target.OrganizationID < 1 || !uuidPattern.MatchString(target.OLTID) || target.PON != 1 || target.ONU < 1 || target.ONU > 255 ||
		!oltFixtureText(target.Serial, 128) || !oltFixtureText(target.Firmware, 128) ||
		sample.OLTFixtureScope != target.OLTFixtureScope || sample.Model != target.Model ||
		sample.Firmware != target.Firmware || len(sample.Varbinds) > 32 || now.Year() < 2000 || ttl < time.Second || ttl > time.Hour {
		return fail()
	}
	columns := map[string]string{}
	add := func(prefix, index string, fields map[int]string) {
		for col, name := range fields {
			columns[fmt.Sprintf("%s.%d.%s", prefix, col, index)] = name
		}
	}
	switch target.Model {
	case "GLOBAL V1600GS":
		index := fmt.Sprintf("1.%d", target.ONU)
		add("1.3.6.1.4.1.37950.1.1.6.1.1.4.1", index, map[int]string{3: "vendor", 5: "serial", 8: "status", 14: "model", 24: "name", 25: "software"})
		add("1.3.6.1.4.1.37950.1.1.6.1.1.3.1", index, map[int]string{3: "temperature", 4: "voltage", 5: "bias", 6: "tx_candidate", 7: "rx_candidate"})
	case "HSGQ G01ID":
		index := fmt.Sprint(16777472 + target.ONU)
		add("1.3.6.1.4.1.50224.3.12.2.1", index, map[int]string{2: "name", 5: "status", 8: "vendor", 9: "model", 11: "version", 13: "software", 15: "serial", 19: "distance_candidate", 20: "up_candidate", 21: "down_candidate", 22: "cause_candidate"})
		out.OpticalQuality = "unsupported"
	default:
		return fail()
	}
	values := map[string]string{}
	for _, row := range sample.Varbinds {
		field, ok := columns[row.OID]
		_, duplicate := values[field]
		if !ok || duplicate || len(row.OID) > 128 || !oltFixtureText(row.Value, 256) {
			return fail()
		}
		values[field] = row.Value
	}
	if sample.ObservedAt == nil || sample.ObservedAt.Year() < 2000 || sample.ObservedAt.After(now) {
		return out, nil
	}
	at := sample.ObservedAt.UTC()
	out.ObservedAt = &at
	if now.Sub(at) > ttl {
		out.Quality = "stale"
		return out, nil
	}
	serial, ok := values["serial"]
	if !ok {
		return out, nil
	}
	if serial != target.Serial {
		out.Quality = "identity_mismatch"
		return out, nil
	}
	out.Quality = "candidate"
	for key, dst := range map[string]**string{"vendor": &out.Vendor, "model": &out.Model, "software": &out.Software} {
		if v, ok := values[key]; ok {
			*dst = &v
		}
	}
	if _, ok := values["status"]; !ok {
		out.StatusQuality = "missing"
	}
	// Unverified status enums and unknown optical scaling cannot become measurements.
	if target.Model == "GLOBAL V1600GS" {
		_, tx := values["tx_candidate"]
		_, rx := values["rx_candidate"]
		if !tx && !rx {
			out.OpticalQuality = "missing"
		}
	}
	return out, nil
}

func oltFixtureText(v string, max int) bool {
	return len(v) > 0 && len(v) <= max && strings.TrimSpace(v) != "" && utf8.ValidString(v) && strings.IndexFunc(v, unicode.IsControl) < 0
}
