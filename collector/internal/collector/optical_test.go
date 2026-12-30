package collector

import "testing"

func TestOpticalIndex(t *testing.T) {
	for raw, want := range map[string]int{"16777473.0.0": 16777473, "16777472.65535.65535": 0, "16777473": 16777473} {
		got, e := hsgqIndexFromOID(raw)
		if e != nil || got != want {
			t.Fatal(raw, got, e)
		}
	}
	if v := scaledOptical("-1900", 0.01, -45, 10); v == nil || *v != -19 {
		t.Fatal(v)
	}
}
