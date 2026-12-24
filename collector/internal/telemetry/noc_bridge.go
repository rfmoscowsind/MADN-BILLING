package telemetry

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"io"
	"strconv"
	"time"
)

const MaxNOCRequestBytes = 8 << 10
const MaxNOCTopologyRequestBytes = 128 << 10
const MaxNOCResponseBytes = 256 << 10

// NOCBridgeRequest is a private process protocol, not a public authorization
// API. Laravel must resolve the current membership, NAS and verified service
// binding before constructing it. Raw identities travel over stdin only.
type NOCBridgeRequest struct {
	ResolutionSeconds int                         `json:"resolution_seconds,omitempty"`
	Operation         string                      `json:"operation"`
	OrganizationID    int64                       `json:"organization_id"`
	NASID             string                      `json:"nas_id,omitempty"`
	Source            string                      `json:"source"`
	Username          string                      `json:"username,omitempty"`
	OwnershipStart    *time.Time                  `json:"ownership_start,omitempty"`
	From              *time.Time                  `json:"from,omitempty"`
	Until             *time.Time                  `json:"until,omitempty"`
	Limit             int                         `json:"limit,omitempty"`
	Cursor            *NOCHistoryCursor           `json:"cursor,omitempty"`
	AsOf              *time.Time                  `json:"as_of,omitempty"`
	Bindings          []NOCTopologyBindingRequest `json:"bindings,omitempty"`
}

func (r NOCBridgeRequest) scope() NOCScope {
	return NOCScope{OrganizationID: r.OrganizationID, NASID: r.NASID, Source: r.Source}
}

// DecodeNOCBridgeRequest rejects oversized, unknown-field and trailing input
// before opening any database connection. Microsecond precision is required
// so ownership boundaries cannot silently round backwards.
func DecodeNOCBridgeRequest(in io.Reader) (NOCBridgeRequest, error) {
	var r NOCBridgeRequest
	raw, err := io.ReadAll(io.LimitReader(in, MaxNOCTopologyRequestBytes+1))
	if err != nil || len(raw) > MaxNOCTopologyRequestBytes || Decode(bytes.NewReader(raw), MaxNOCTopologyRequestBytes, &r) != nil {
		return NOCBridgeRequest{}, ErrNOCScope
	}
	var fields map[string]json.RawMessage
	if json.Unmarshal(raw, &fields) != nil || fields == nil {
		return NOCBridgeRequest{}, ErrNOCScope
	}
	if r.Operation == "topology" {
		if len(fields) != 5 || r.validateTopology() != nil {
			return NOCBridgeRequest{}, ErrNOCScope
		}
		for _, key := range []string{"operation", "organization_id", "source", "as_of", "bindings"} {
			if _, ok := fields[key]; !ok {
				return NOCBridgeRequest{}, ErrNOCScope
			}
		}
		return r, nil
	}
	if len(raw) > MaxNOCRequestBytes || r.scope().validate() != nil {
		return NOCBridgeRequest{}, ErrNOCScope
	}
	if _, ok := fields["as_of"]; ok {
		return NOCBridgeRequest{}, ErrNOCScope
	}
	if _, ok := fields["bindings"]; ok {
		return NOCBridgeRequest{}, ErrNOCScope
	}
	if r.Operation != "rollups" {
		if _, ok := fields["resolution_seconds"]; ok {
			return NOCBridgeRequest{}, ErrNOCScope
		}
	}
	if r.Operation == "health" {
		if r.Username != "" || r.OwnershipStart != nil || r.From != nil ||
			r.Until != nil || r.Limit != 0 || r.Cursor != nil {
			return NOCBridgeRequest{}, ErrNOCScope
		}
		return r, nil
	}
	if (r.Operation != "traffic" && r.Operation != "history" && r.Operation != "rollups") ||
		!validIdentity(r.Username) || r.OwnershipStart == nil || r.From == nil || r.Until == nil {
		return NOCBridgeRequest{}, ErrNOCScope
	}
	if r.OwnershipStart.Year() < 2000 || r.OwnershipStart.After(*r.From) ||
		!normalizedTime(*r.OwnershipStart).Equal(*r.OwnershipStart) {
		return NOCBridgeRequest{}, ErrNOCScope
	}
	maximum := 24 * time.Hour
	if r.Operation == "rollups" {
		if !rollupResolution(r.ResolutionSeconds) {
			return NOCBridgeRequest{}, ErrNOCScope
		}
		maximum = time.Duration(r.ResolutionSeconds) * 500 * time.Second
	}
	if r.Operation == "history" {
		maximum = 7 * 24 * time.Hour
		if r.Source != "radius" || r.Limit < 1 || r.Limit > 100 {
			return NOCBridgeRequest{}, ErrNOCScope
		}
		if r.Cursor != nil && (!opaqueSubscriber.MatchString(r.Cursor.RecordKey) ||
			r.Cursor.LastReportedStop.Before(*r.From) || !r.Cursor.LastReportedStop.Before(*r.Until) ||
			!normalizedTime(r.Cursor.LastReportedStop).Equal(r.Cursor.LastReportedStop)) {
			return NOCBridgeRequest{}, ErrNOCScope
		}
	} else if r.Limit != 0 || r.Cursor != nil {
		return NOCBridgeRequest{}, ErrNOCScope
	}
	if validateNOCWindow(*r.From, *r.Until, maximum) != nil {
		return NOCBridgeRequest{}, ErrNOCScope
	}
	return r, nil
}

type nocTrafficResponse struct {
	Buckets         []NOCTrafficBucket `json:"buckets"`
	IntervalSeconds int                `json:"interval_seconds"`
}

type nocHistoryResponseItem struct {
	RecordKey        string     `json:"record_key"`
	LastReportedStop time.Time  `json:"last_reported_stop"`
	Quality          string     `json:"quality"`
	EvidenceVersions int64      `json:"evidence_versions"`
	StartedAt        *time.Time `json:"started_at"`
	StoppedAt        *time.Time `json:"stopped_at"`
	DurationSeconds  *int64     `json:"duration_seconds"`
	DownloadBytes    *string    `json:"download_bytes"`
	UploadBytes      *string    `json:"upload_bytes"`
	TerminateCause   *string    `json:"terminate_cause"`
}

type nocHistoryResponse struct {
	Items []nocHistoryResponseItem `json:"items"`
	Next  *NOCHistoryCursor        `json:"next"`
}

func decimalBytes(n *int64) *string {
	if n == nil {
		return nil
	}
	s := strconv.FormatInt(*n, 10)
	return &s
}

func historyResponse(page NOCHistoryPage) nocHistoryResponse {
	out := nocHistoryResponse{Items: make([]nocHistoryResponseItem, 0, len(page.Items)), Next: page.Next}
	for _, item := range page.Items {
		out.Items = append(out.Items, nocHistoryResponseItem{
			RecordKey: item.RecordKey, LastReportedStop: item.LastReportedStop,
			Quality: item.Quality, EvidenceVersions: item.EvidenceVersions,
			StartedAt: item.StartedAt, StoppedAt: item.StoppedAt, DurationSeconds: item.DurationSeconds,
			DownloadBytes: decimalBytes(item.DownloadBytes), UploadBytes: decimalBytes(item.UploadBytes),
			TerminateCause: item.TerminateCause,
		})
	}
	return out
}

// RunNOCBridge performs one authorized query, with no listener, network device
// reads, writes or shell execution. Caller supplies private server-side config.
// A trusted parent process must bound stdin delivery and total process lifetime;
// the context bounds all database work to five seconds, including connection.
func RunNOCBridge(ctx context.Context, in io.Reader, out io.Writer, dsn, encodedKey string) error {
	ctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	r, err := DecodeNOCBridgeRequest(in)
	if err != nil {
		return err
	}
	var subscriber string
	var targets []NOCTopologyTarget
	if r.Operation != "health" {
		key, e := base64.StdEncoding.DecodeString(encodedKey)
		if e != nil || len(key) != 32 {
			return errors.New("NOC identity configuration unavailable")
		}
		if r.Operation == "topology" {
			targets = make([]NOCTopologyTarget, 0, len(r.Bindings))
			for _, binding := range r.Bindings {
				stream := Stream{OrganizationID: r.OrganizationID, NASID: binding.NASID, Source: r.Source}
				targets = append(targets, NOCTopologyTarget{
					Ref: binding.Ref, NASID: binding.NASID, SubscriberKey: opaque(key, stream, "subscriber", binding.Username),
					OwnershipStart: binding.OwnershipStart, EvidenceStart: binding.EvidenceStart,
				})
			}
		} else {
			subscriber = opaque(key, Stream{OrganizationID: r.OrganizationID, NASID: r.NASID, Source: r.Source}, "subscriber", r.Username)
		}
	}
	query, err := OpenNOC(ctx, dsn)
	if err != nil {
		return errors.New("NOC query unavailable")
	}
	defer query.Close()
	var data any
	switch r.Operation {
	case "health":
		data, err = query.LatestPoll(ctx, r.scope(), time.Now())
	case "traffic":
		var buckets []NOCTrafficBucket
		buckets, err = query.Traffic(ctx, r.scope(), subscriber, *r.From, *r.Until)
		data = nocTrafficResponse{Buckets: buckets, IntervalSeconds: 300}
	case "rollups":
		var buckets []NOCTrafficBucket
		buckets, err = query.TrafficRollups(ctx, r.scope(), subscriber, *r.OwnershipStart, *r.From, *r.Until, r.ResolutionSeconds)
		data = nocTrafficResponse{Buckets: buckets, IntervalSeconds: r.ResolutionSeconds}
	case "history":
		var page NOCHistoryPage
		page, err = query.ClosedSessionsOwned(ctx, r.scope(), subscriber,
			*r.OwnershipStart, *r.From, *r.Until, r.Limit, r.Cursor)
		data = historyResponse(page)
	case "topology":
		data, err = query.Topology(ctx, r.OrganizationID, r.Source, *r.AsOf, targets)
	}
	if err != nil || ctx.Err() != nil {
		return errors.New("NOC query unavailable")
	}
	body, err := json.Marshal(struct {
		Data any `json:"data"`
	}{Data: data})
	if err != nil || len(body) >= MaxNOCResponseBytes {
		return errors.New("NOC response unavailable")
	}
	body = append(body, '\n')
	n, err := out.Write(body)
	if err != nil || n != len(body) {
		return errors.New("NOC response incomplete")
	}
	return nil
}
