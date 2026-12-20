package telemetry

import (
    "strings"
    "testing"
)

func TestRetainedTrafficBridgeContract(t *testing.T) {
    base:=`{"operation":"rollups","organization_id":1,"nas_id":"91000000-0000-4000-8000-000000000001","source":"routeros","username":"synthetic","ownership_start":"2026-01-01T00:00:00Z","from":"2026-01-01T00:00:00Z","until":"2026-03-01T00:00:00Z","resolution_seconds":86400}`
    r,e:=DecodeNOCBridgeRequest(strings.NewReader(base));check(t,e)
    if r.ResolutionSeconds!=86400 || r.Operation!="rollups" { t.Fatal("retained traffic contract changed") }
    for _,bad:=range []string{
        strings.Replace(base,`"resolution_seconds":86400`,`"resolution_seconds":300`,1),
        strings.Replace(base,`"resolution_seconds":86400`,`"resolution_seconds":60`,1),
        strings.Replace(base,`"operation":"rollups"`,`"operation":"traffic"`,1),
        strings.Replace(base,`"source":"routeros"`,`"source":"combined"`,1),
        strings.Replace(base,`"ownership_start":"2026-01-01T00:00:00Z"`,`"ownership_start":"2026-02-01T00:00:00Z"`,1),
    } { if _,e:=DecodeNOCBridgeRequest(strings.NewReader(bad));e==nil { t.Fatal("invalid retained traffic contract accepted") } }
}
