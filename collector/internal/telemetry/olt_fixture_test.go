package telemetry

import (
	"encoding/json"
	"fmt"
	"strings"
	"testing"
	"time"
)

func TestOLTFixtureCandidateLayouts(t *testing.T) {
	now := time.Date(2026, 12, 18, 0, 0, 0, 0, time.UTC)
	at := now.Add(-time.Minute)
	for _, model := range []string{"GLOBAL V1600GS", "HSGQ G01ID"} {
		t.Run(model, func(t *testing.T) {
			target, s := oltFixturePair(model, &at)
			out, err := DecodeOLTFixture(target, s, now, 15*time.Minute)
			if err != nil || out.Quality != "candidate" || out.Source != "fixture_only" || out.Model == nil || *out.Model != "QA-ONU" || out.Vendor == nil || *out.Vendor != "QA-VENDOR" || out.Software == nil || *out.Software != "qa-1" || out.StatusQuality != "unverified" || out.OLTFixtureScope != target.OLTFixtureScope || out.ObservedAt == nil || !out.ObservedAt.Equal(at) {
				t.Fatalf("unexpected output %+v %v", out, err)
			}
			q := "unverified"
			if model == "HSGQ G01ID" {
				q = "unsupported"
			}
			if out.OpticalQuality != q {
				t.Fatal(out.OpticalQuality)
			}
			assertNoOLTMeasurements(t, out)
			b, _ := json.Marshal(out)
			if strings.Contains(string(b), target.Serial) {
				t.Fatal("serial escaped")
			}
		})
	}
}

func TestOLTFixtureRejectsBadScopeAndAmbiguousData(t *testing.T) {
	now := time.Date(2026, 12, 18, 0, 0, 0, 0, time.UTC)
	at := now.Add(-time.Minute)
	for _, model := range []string{"GLOBAL V1600GS", "HSGQ G01ID"} {
		for _, tc := range []string{"org", "olt", "pon", "onu", "model", "firmware", "duplicate", "other_oid", "other_index", "over_limit", "control", "unknown_layout", "unsupported_pon"} {
			t.Run(model+"/"+tc, func(t *testing.T) {
				target, s := oltFixturePair(model, &at)
				switch tc {
				case "org":
					s.OrganizationID++
				case "olt":
					s.OLTID = "00000000-0000-4000-8000-000000000999"
				case "pon":
					s.PON++
				case "onu":
					s.ONU++
				case "model":
					s.Model = "G02ID"
				case "firmware":
					s.Firmware = "qa-new"
				case "duplicate":
					s.Varbinds = append(s.Varbinds, s.Varbinds[0])
				case "other_oid":
					s.Varbinds[0].OID = "1.3.6.1.4.1.999.1"
				case "other_index":
					if model == "GLOBAL V1600GS" {
						s.Varbinds[0].OID = "1.3.6.1.4.1.37950.1.1.6.1.1.4.1.5.1.8"
					} else {
						s.Varbinds[0].OID = "1.3.6.1.4.1.50224.3.12.2.1.15.16777480"
					}
				case "over_limit":
					s.Varbinds = make([]OLTFixtureVarbind, 33)
				case "control":
					s.Varbinds[0].Value = "qa\nserial"
				case "unknown_layout":
					target.Model = "OTHER"
					s.Model = target.Model
				case "unsupported_pon":
					target.PON = 2
					s.PON = 2
				}
				if _, err := DecodeOLTFixture(target, s, now, 15*time.Minute); err == nil {
					t.Fatal("bad fixture accepted")
				}
			})
		}
	}
}

func TestOLTFixtureMissingStaleAndIdentityEvidence(t *testing.T) {
	now := time.Date(2026, 12, 18, 0, 0, 0, 0, time.UTC)
	at := now.Add(-time.Minute)
	for _, tc := range []string{"missing_time", "old_clock", "future", "stale", "missing_serial", "wrong_serial", "missing_status", "missing_optics"} {
		t.Run(tc, func(t *testing.T) {
			target, s := oltFixturePair("GLOBAL V1600GS", &at)
			expected := "unknown"
			switch tc {
			case "missing_time":
				s.ObservedAt = nil
			case "old_clock":
				v := time.Unix(0, 0)
				s.ObservedAt = &v
			case "future":
				v := now.Add(time.Second)
				s.ObservedAt = &v
			case "stale":
				v := now.Add(-901 * time.Second)
				s.ObservedAt = &v
				expected = "stale"
			case "missing_serial":
				s.Varbinds = s.Varbinds[1:]
			case "wrong_serial":
				s.Varbinds[0].Value = "OTHER"
				expected = "identity_mismatch"
			case "missing_status":
				s.Varbinds = append(s.Varbinds[:4], s.Varbinds[5:]...)
				expected = "candidate"
			case "missing_optics":
				s.Varbinds = s.Varbinds[:5]
				expected = "candidate"
			}
			out, err := DecodeOLTFixture(target, s, now, 15*time.Minute)
			if err != nil || out.Quality != expected {
				t.Fatalf("%+v %v", out, err)
			}
			assertNoOLTMeasurements(t, out)
			if expected != "candidate" && (out.Model != nil || out.Vendor != nil || out.Software != nil) {
				t.Fatal("unverified inventory")
			}
			if tc == "missing_status" && out.StatusQuality != "missing" {
				t.Fatal(out.StatusQuality)
			}
			if tc == "missing_optics" && out.OpticalQuality != "missing" {
				t.Fatal(out.OpticalQuality)
			}
		})
	}
}
func assertNoOLTMeasurements(t *testing.T, out OLTFixtureObservation) {
	t.Helper()
	if out.Status != nil || out.DistanceM != nil || out.ONURxDBm != nil || out.ONUTxDBm != nil || out.OLTRxDBm != nil {
		t.Fatal("unverified physical values exposed")
	}
}
func oltFixturePair(model string, at *time.Time) (OLTFixtureTarget, OLTFixture) {
	scope := OLTFixtureScope{OrganizationID: 815, OLTID: "00000000-0000-4000-8000-000000000815", PON: 1, ONU: 7}
	target := OLTFixtureTarget{OLTFixtureScope: scope, Model: model, Firmware: "synthetic-firmware", Serial: "QA-PRIVATE-SERIAL"}
	s := OLTFixture{OLTFixtureScope: scope, Model: model, Firmware: target.Firmware, ObservedAt: at}
	prefix, index, cols := "1.3.6.1.4.1.37950.1.1.6.1.1.4.1", "1.7", []int{5, 3, 14, 25, 8}
	if model == "HSGQ G01ID" {
		prefix, index, cols = "1.3.6.1.4.1.50224.3.12.2.1", "16777479", []int{15, 8, 9, 13, 5}
	}
	for i, v := range []string{target.Serial, "QA-VENDOR", "QA-ONU", "qa-1", "0"} {
		s.Varbinds = append(s.Varbinds, OLTFixtureVarbind{OID: fmt.Sprintf("%s.%d.%s", prefix, cols[i], index), Value: v})
	}
	if model == "GLOBAL V1600GS" {
		s.Varbinds = append(s.Varbinds, OLTFixtureVarbind{"1.3.6.1.4.1.37950.1.1.6.1.1.3.1.6.1.7", "0"}, OLTFixtureVarbind{"1.3.6.1.4.1.37950.1.1.6.1.1.3.1.7.1.7", "-2300"})
	}
	return target, s
}
