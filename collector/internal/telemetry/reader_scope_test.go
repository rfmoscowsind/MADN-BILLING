package telemetry

import (
	"context"
	"encoding/base64"
	"fmt"
	"net/http"
	"net/http/httptest"
	"sync/atomic"
	"testing"
)

func TestReadersRejectChangedStreamBeforePolling(t *testing.T) {
	t.Setenv("MADN_TELEMETRY_ID_KEY", base64.StdEncoding.EncodeToString(qaKey()))
	t.Setenv("QA_SCOPE_USER", "synthetic-reader")
	t.Setenv("QA_SCOPE_PASSWORD", "synthetic-password")
	var requests atomic.Int32
	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests.Add(1)
		fmt.Fprint(w, "[]")
	}))
	defer server.Close()
	c := configFor(t, 1)
	c.Targets[0].Fixture = ""
	c.Targets[0].Router = &RouterTarget{Origin: server.URL, CAFile: routerTestCA(t, server), UsernameEnv: "QA_SCOPE_USER", PasswordEnv: "QA_SCOPE_PASSWORD"}
	r, err := NewReaders(c, true)
	check(t, err)
	defer r.Close()
	target := c.Targets[0]
	for name, mutate := range map[string]func(*Target){
		"organization":     func(v *Target) { v.OrganizationID++ },
		"source":           func(v *Target) { v.Source = "radius" },
		"unconfigured NAS": func(v *Target) { v.NASID = "00000000-0000-4000-8000-000000000099" },
	} {
		t.Run(name, func(t *testing.T) {
			changed := target
			mutate(&changed)
			if _, err := r.Poll(context.Background(), changed); err == nil || err.Error() != "poll stream mismatch" {
				t.Fatal("configured source accepted changed stream")
			}
		})
	}
	if requests.Load() != 0 {
		t.Fatal("rejected stream reached source")
	}
	observation, err := r.Poll(context.Background(), target)
	check(t, err)
	if requests.Load() != 4 || observation.State != "complete" || len(observation.Sessions) != 0 {
		t.Fatal("exact configured stream did not reach source once")
	}
}
