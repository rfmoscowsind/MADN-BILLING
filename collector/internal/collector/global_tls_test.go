package collector

import (
	"crypto/sha256"
	"fmt"
	"net/http"
	"net/http/httptest"
	"net/url"
	"testing"
)

func TestGlobalTLSCertificatePin(t *testing.T) {
	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(200) }))
	defer server.Close()
	base, _ := url.Parse(server.URL)
	pin := fmt.Sprintf("%x", sha256.Sum256(server.Certificate().Raw))
	tr, err := globalTransport(Config{GlobalTLSVerify: true, GlobalCertSHA256: pin}, base)
	if err != nil {
		t.Fatal(err)
	}
	defer tr.CloseIdleConnections()
	r, err := (&http.Client{Transport: tr}).Get(server.URL)
	if err != nil {
		t.Fatal("matching pin rejected", err)
	}
	r.Body.Close()
	bad, err := globalTransport(Config{GlobalTLSVerify: true, GlobalCertSHA256: fmt.Sprintf("%064d", 0)}, base)
	if err != nil {
		t.Fatal(err)
	}
	defer bad.CloseIdleConnections()
	if r, err := (&http.Client{Transport: bad}).Get(server.URL); err == nil {
		r.Body.Close()
		t.Fatal("mismatched pin accepted")
	}
	if _, err = globalTransport(Config{GlobalCertSHA256: "bad"}, base); err == nil {
		t.Fatal("invalid pin accepted")
	}
}
func TestPrivateACSOptIn(t *testing.T) {
	t.Setenv("TELEMETRY_DSN", "unit-test")
	t.Setenv("ACS_USER", "")
	t.Setenv("ACS_PASS", "")
	t.Setenv("ACS_URL", "http://10.0.0.2:7557")
	t.Setenv("ACS_ALLOW_UNAUTHENTICATED", "false")
	if _, err := LoadConfig(); err == nil {
		t.Fatal("unauthenticated ACS accepted without explicit opt-in")
	}
	t.Setenv("ACS_ALLOW_UNAUTHENTICATED", "true")
	if _, err := LoadConfig(); err != nil {
		t.Fatal(err)
	}
	t.Setenv("ACS_URL", "https://example.invalid")
	if _, err := LoadConfig(); err == nil {
		t.Fatal("unauthenticated public ACS accepted")
	}
	t.Setenv("ACS_USER", "sample")
	if _, err := LoadConfig(); err == nil {
		t.Fatal("partial ACS credentials accepted")
	}
}
