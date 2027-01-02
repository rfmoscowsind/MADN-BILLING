package collector

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

func readACS(ctx context.Context, cfg Config) ([]ACSSample, error) {
	base, err := url.Parse(cfg.ACSURL)
	if err != nil || (base.Scheme != "http" && base.Scheme != "https") || base.Host == "" {
		return nil, errors.New("ACS_URL must be an absolute HTTP(S) URL")
	}
	base.Path = strings.TrimRight(base.Path, "/") + "/devices/"
	query := base.Query()
	query.Set("projection", strings.Join(append([]string{"_id", "_deviceId", "_lastInform", "InternetGatewayDevice.DeviceInfo.SerialNumber", "InternetGatewayDevice.DeviceInfo.ProductClass", "InternetGatewayDevice.DeviceInfo.Manufacturer", "Device.DeviceInfo.SerialNumber", "Device.DeviceInfo.ProductClass", "Device.DeviceInfo.Manufacturer"}, pppoePaths()...), ","))
	base.RawQuery = query.Encode()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, base.String(), nil)
	if err != nil {
		return nil, err
	}
	if cfg.ACSUser != "" {
		req.SetBasicAuth(cfg.ACSUser, cfg.ACSPass)
	}
	req.Header.Set("Accept", "application/json")
	client := &http.Client{Timeout: cfg.HTTPTimeout}
	resp, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("ACS NBI returned HTTP %d", resp.StatusCode)
	}
	body, err := io.ReadAll(io.LimitReader(resp.Body, 16<<20))
	if err != nil {
		return nil, err
	}
	var devices []map[string]any
	if err := json.Unmarshal(body, &devices); err != nil {
		return nil, fmt.Errorf("ACS NBI returned invalid device JSON: %w", err)
	}
	now := time.Now().UTC()
	out := make([]ACSSample, 0, len(devices))
	for _, device := range devices {
		serial := firstString(
			lookupPath(device, "InternetGatewayDevice.DeviceInfo.SerialNumber._value"),
			lookupPath(device, "Device.DeviceInfo.SerialNumber._value"),
			lookupPath(device, "_deviceId.SerialNumber"),
			lookupPath(device, "_deviceId._SerialNumber"),
		)
		if serial == "" {
			id := stringValue(device["_id"])
			parts := strings.Split(id, "-")
			if len(parts) >= 3 {
				serial = parts[len(parts)-1]
			}
		}
		if serial == "" {
			continue
		}
		productClass := firstString(
			lookupPath(device, "InternetGatewayDevice.DeviceInfo.ProductClass._value"),
			lookupPath(device, "Device.DeviceInfo.ProductClass._value"),
		)
		manufacturer := firstString(
			lookupPath(device, "InternetGatewayDevice.DeviceInfo.Manufacturer._value"),
			lookupPath(device, "Device.DeviceInfo.Manufacturer._value"),
		)
		lastInform, _ := time.Parse(time.RFC3339Nano, stringValue(device["_lastInform"]))
		out = append(out, ACSSample{
			At: now, Serial: serial, ProductClass: stringPointer(productClass),
			Manufacturer: stringPointer(manufacturer), LastInform: timePointer(lastInform), PPPoECandidates: projectedPPPoE(device),
		})
	}
	return out, nil
}

func lookupPath(root map[string]any, path string) any {
	var current any = root
	for _, part := range strings.Split(path, ".") {
		m, ok := current.(map[string]any)
		if !ok {
			return nil
		}
		current = m[part]
	}
	return current
}

func stringValue(v any) string {
	switch x := v.(type) {
	case string:
		return strings.TrimSpace(x)
	case json.Number:
		return x.String()
	default:
		return ""
	}
}

func firstString(values ...any) string {
	for _, value := range values {
		if s := stringValue(value); s != "" {
			return s
		}
	}
	return ""
}

func stringPointer(s string) *string {
	if s == "" {
		return nil
	}
	return &s
}

func timePointer(t time.Time) *time.Time {
	if t.IsZero() {
		return nil
	}
	t = t.UTC()
	return &t
}

// Evidence only; an ACS username can be stale, wrong, or a second WAN.
// Never project authentication secrets or automatically bind a customer.
type PPPoEEvidence struct {
	Username   string     `json:"username"`
	Parameter  string     `json:"parameter"`
	ObservedAt *time.Time `json:"observed_at,omitempty"`
}

func pppoePaths() []string {
	// ponytail: bounded standard instance indices; extend on confirmed vendor
	// layout, never fetch the full WAN subtree (which can contain secrets).
	var paths []string
	for w := 1; w <= 2; w++ {
		for c := 1; c <= 9; c++ {
			for p := 1; p <= 2; p++ {
				paths = append(paths, fmt.Sprintf("InternetGatewayDevice.WANDevice.%d.WANConnectionDevice.%d.WANPPPConnection.%d.Username", w, c, p))
			}
		}
	}
	for p := 1; p <= 9; p++ {
		paths = append(paths, fmt.Sprintf("Device.PPP.Interface.%d.Username", p))
	}
	return paths
}

func projectedPPPoE(device map[string]any) []PPPoEEvidence {
	out := []PPPoEEvidence{}
	for _, path := range pppoePaths() {
		username := stringValue(lookupPath(device, path+"._value"))
		if username == "" || len(username) > 128 || strings.ContainsAny(username, "\r\n\x00") {
			continue
		}
		at, _ := time.Parse(time.RFC3339Nano, stringValue(lookupPath(device, path+"._timestamp")))
		out = append(out, PPPoEEvidence{Username: username, Parameter: path, ObservedAt: timePointer(at)})
	}
	return out
}
