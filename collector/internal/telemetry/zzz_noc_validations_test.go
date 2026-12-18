package telemetry

import (
	"context"
	"strings"
	"testing"
	"time"
)

func TestNOCValidation(t *testing.T) {
	now := normalizedTime(time.Now())
	scope := NOCScope{OrganizationID: 1, NASID: "00000000-0000-4000-8000-000000000001", Source: "routeros"}
	check(t, scope.validate())
	for _, bad := range []NOCScope{
		{OrganizationID: 0, NASID: scope.NASID, Source: scope.Source},
		{OrganizationID: 1, NASID: "bad", Source: scope.Source},
		{OrganizationID: 1, NASID: scope.NASID, Source: ""},
		{OrganizationID: 1, NASID: scope.NASID, Source: "routeros,radius"},
	} {
		if bad.validate() == nil {
			t.Fatalf("accepted unsafe scope %+v", bad)
		}
	}
	check(t, validateNOCWindow(now.Add(-time.Hour), now, 24*time.Hour))
	for _, w := range [][2]time.Time{
		{now, now}, {now.Add(-25 * time.Hour), now},
		{now, now.Add(time.Minute)}, {now.Add(-time.Minute).Add(time.Nanosecond), now},
	} {
		if validateNOCWindow(w[0], w[1], 24*time.Hour) == nil {
			t.Fatal("accepted unsafe window")
		}
	}
	for _, dsn := range []string{
		"", "host=/tmp dbname=madn_test user=qa sslmode=disable",
		"host=127.0.0.1 dbname=madn_telemetry_test user=qa sslmode=disable",
		"host=127.0.0.1 dbname=madn_telemetry_test user=qa sslmode=require",
	} {
		svc, err := OpenNOC(context.Background(), dsn)
		if err == nil {
			svc.Close()
			t.Fatalf("accepted unsafe DSN %q", dsn)
		}
	}
	if opaqueSubscriber.MatchString("subscriber-1") || opaqueSubscriber.MatchString(strings.Repeat("F", 64)) {
		t.Fatal("accepted noncanonical or raw subscriber key")
	}
}
