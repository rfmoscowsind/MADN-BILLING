# M3.2a — Cached CPE snapshots

This slice implements an authorized, read-only CPE view for PRD R05/R06 using an existing confirmed observed binding. It reads the GenieACS NBI cache and reports identity correlation, observation freshness and explicitly configured capabilities. It introduces no database migration, device task, background poller or OLT adapter. It is a fixture-backed part of M3.2; model/firmware validation and live acceptance remain separate gates.

## HTTP and authorization

`GET /api/v1/organizations/{organization}/noc/nas/{nas}/bindings/{binding}/cpe`

The request accepts no query parameters or request body. It requires a valid authenticated identity session and all of `telemetry.read`, `network.read` and `subscriptions.read`. These permissions grant organization-wide staff access, as in [NOC-APPLICATION.md](NOC-APPLICATION.md); this is not a customer portal endpoint.

The controller resolves the NAS and unreleased confirmed binding within the requested organization, joins the subscription within that same organization, and excludes cancelled subscriptions. It rechecks the active binding and its stored device identity after the external read. Discovery results, desired usernames and IP addresses cannot substitute for a confirmed binding. Authorization and object checks run before contacting ACS.

Successful responses use `{ "data": { ... } }`. Missing devices return a successful observation with `state: "missing"`; transport/configuration failures return a generic 503. Other application responses include 401 for missing/expired sessions, 403 for missing permissions, 404 for inaccessible or no-longer-active objects, 422 for extra query parameters or a nonempty request body, and 429 for rate limits. Private upstream error messages and credentials are never returned.

## Runtime configuration

`config/cpe.php` defines a separate `MADN_CPE_ENABLED` switch, default `false`. A disabled reader performs no network request. Enabling this reader does not enable provisioning, discovery or device refresh tasks. It reuses the private `network.organization_id` and `network.acs` transport settings from `config/network.php`:

| Setting | Requirement |
| --- | --- |
| `MADN_CPE_ENABLED` | Explicitly enable the cached reader in an authorized environment |
| `MADN_PROVISIONING_ORGANIZATION_ID` | Existing organization scope setting; must equal the requested organization and stored binding organization |
| `MADN_ACS_READ_JSON` | HTTPS NBI origin; optional complete Basic-auth pair and readable CA file; no URL credentials, query, fragment or path prefix |
| `MADN_CPE_PROFILES_JSON` | Dictionary keyed by exact NAS UUID; legacy profile or exact binding profiles |
| `cpe.freshness_seconds` | Server-side configuration, default 900; valid range 60–3600 seconds |

Keep transport credentials in private runtime configuration. The existing organization variable's name does not imply permission to enable provisioning writes. This implementation supports the one configured ACS organization; an unmatched organization fails closed.

Every NAS profile requires `wan_scope: "single_pppoe"` or `"unsupported"`, with mandatory `serial` and `username` paths. Optional paths are `manufacturer`, `model`, `firmware`, `uptime_seconds`, `wan_mode` and `wan_status`. Paths must name exact parameters; wildcards, aliases, duplicate paths and recognizable secret parameters are rejected. The server never searches for the first WAN instance.

The following is the **synthetic test profile**, not a model compatibility claim or a deployable vendor configuration:

```json
{
  "00000000-0000-4000-8000-000000000815": {
    "wan_scope": "single_pppoe",
    "paths": {
      "serial": "Device.Info.Serial",
      "username": "Device.WAN.Username",
      "manufacturer": "Device.Info.Manufacturer",
      "model": "Device.Info.Model",
      "firmware": "Device.Info.Firmware",
      "uptime_seconds": "Device.Info.UpTime",
      "wan_mode": "Device.WAN.ConnectionType",
      "wan_status": "Device.WAN.ConnectionStatus"
    }
  }
}
```

A single profile applies to every eligible binding on that NAS. Enable `single_pppoe` only where the configured paths and WAN semantics have been verified for the relevant devices. A mixed fleet or ambiguous multi-WAN topology needs a validated mapping before it can report WAN status. `unsupported` can expose verified generic metadata while keeping WAN fields null and unsupported; it still requires fresh serial and username correlation. Omit an unverified NAS profile to prevent its ACS read entirely.

## Mixed device fleets and explicit WAN selection

For a NAS with differing devices or WAN paths, use a NAS entry containing only a
`bindings` dictionary keyed by the confirmed, unreleased binding UUID. Each
entry has the existing `wan_scope` and `paths`, plus exact, operator-verified
`expected_model` and `expected_firmware`. The following is a synthetic example
(no claim of compatibility with a particular vendor):

```json
{
  "00000000-0000-4000-8000-000000000815": {
    "bindings": {
      "00000000-0000-4000-8000-000000000816": {
        "wan_scope": "single_pppoe",
        "expected_model": "QA Model A",
        "expected_firmware": "qa-1.0",
        "paths": {
          "serial": "Device.Info.Serial",
          "model": "Device.Info.Model",
          "firmware": "Device.Info.Firmware",
          "username": "Device.WAN.4.Username",
          "wan_mode": "Device.WAN.4.ConnectionType",
          "wan_status": "Device.WAN.4.ConnectionStatus"
        }
      }
    }
  }
}
```

Different binding UUIDs can select different exact WAN instances on the same
NAS. In this form, `single_pppoe` means one explicitly selected, verified PPP
connection for that binding, not that the device physically has only one WAN.
Mode/status paths, when supplied, must share the username path's exact parent.
The old NAS-wide profile still works for verified homogeneous fleets; the two
forms cannot be mixed for one NAS. There is no first-WAN fallback, wildcard,
automatic model discovery, or fallback after a binding is released/recreated.
An absent or invalid configured binding fails before contacting NBI (503).
A stale, missing or different model/firmware observation produces unknown
correlation and null values; matching the selected model/firmware never
substitutes for fresh exact serial, PPP username and Inform evidence. The
selected WAN is read with the existing single bounded GET and response schema.

These private mappings are configuration, not a new approval workflow or
automatic CPE onboarding system. Do not populate them from historical examples
without authorized validation. Remove obsolete mapping entries on rebind.
Rollback: disable the cached reader and restore the prior configuration/code.
No migration or public API shape changes.

## Read boundary

The only upstream operation is `GET /devices`, with an exact stored `acs_device_id` query, `limit=2`, and a projection containing `_id`, `_lastInform`, and only the configured parameters' `_value` and `_timestamp`. Query parameters are encoded by the HTTP client. The returned array must contain either no device or exactly the requested device. Duplicate, malformed or differently identified rows are unavailable results.

The reader verifies TLS, forbids redirects, requests an uncompressed response and rejects compressed bodies. The reader requires PHP cURL and explicitly uses the cURL handler. Its connection timeout is at most two seconds and its entire transfer is limited by the remaining five-second monotonic budget. A bounded writable sink rejects body bytes beyond 256 KiB during transfer, even when Content-Length is absent or false. A second cap and deadline check protect decoding. Missing cURL support fails closed before a request. Only HTTP 200 is accepted. No raw NBI tree is returned or persisted by this slice.

The UI's manual refresh repeats the cache read. It does not request fresh CPE parameters, initiate a connection request, post tasks, update presets, reboot equipment or write MongoDB. GenieACS documents collection reads and task creation as separate operations in its [NBI API reference](https://docs.genieacs.com/en/stable/api-reference.html). A cached value's age remains relevant even after a successful HTTP read; see the documented [parameter refresh timestamps](https://docs.genieacs.com/en/stable/provisions.html#declare-path-timestamps-values).

## Response and evidence semantics

| Property | Values / meaning |
| --- | --- |
| `source` | Always `genieacs_cache` |
| `read_at` | Server UTC time when this response was normalized; not a CPE observation timestamp |
| `last_inform_at` | Valid source inform timestamp, otherwise null |
| `freshness` | `fresh`, `stale` or `unknown`, based on last Inform |
| `state` | `observed`, `stale`, `unknown`, `missing` or `identity_mismatch` |
| `correlation` | `matched`, `unknown` or `mismatch` |
| `fields` | Fixed keys: `manufacturer`, `model`, `firmware`, `uptime_seconds`, `wan_mode`, `wan_status` |

Every field has `{ "value": ..., "observed_at": ..., "quality": ... }`. Field quality is `fresh`, `stale`, `missing`, `unsupported`, `invalid` or `unverified`. All non-fresh values are null. A valid old per-parameter timestamp can remain visible with a stale quality marker. An absent or unsupported value is never substituted with zero.

Timestamps require a valid absolute ISO 8601 date, explicit timezone and at most six fractional-second digits. Relative dates, impossible calendar dates and future timestamps are rejected. Last Inform and both serial/username parameter timestamps must be within the freshness window before any generic field value is exposed. A fresh serial or username mismatch produces `identity_mismatch`; stale, missing or invalid identity evidence produces unknown correlation. All displayed values remain null unless correlation is matched.

The stored binding columns are `serial`, `pppoe_username` and `acs_device_id`. A changing dynamically assigned IP does not invalidate this identity match: this reader neither compares the historical `observed_ip` nor projects or exposes an IP address. Raw usernames, serials, device IDs, passwords and unprojected NBI values are absent from the response.

Manufacturer/model/firmware are bounded strings. Uptime is an integer in seconds, from 0 through 4,294,967,295, safe for exact JavaScript representation. WAN mappings are deliberately narrow:

| Reported value | Normalized result |
| --- | --- |
| ConnectionType `IP_Routed` under a verified single-PPPoE profile | `wan_mode: routed_pppoe` |
| ConnectionType `PPPoE_Bridged` or `IP_Bridged` | `wan_mode: bridge`; WAN status unsupported |
| ConnectionStatus `Connected` / `Disconnected` | `connected` / `disconnected`, only when mode is freshly verified as routed PPPoE |
| ConnectionStatus `Connecting` / `Authenticating` | `connecting`, with the same mode requirement |
| Other modes/statuses or an unsupported WAN profile | Null with explicit unsupported quality |

The Broadband Forum [TR-098 data model](https://cwmp-data-models.broadband-forum.org/tr-098-1-0-0.html) defines connection type and connection status separately. Device-specific path/enum compatibility must still be verified. A reported connected state is evidence from that WAN parameter, not proof of internet reachability. A missing device, stale Inform, bridge or ambiguous WAN is never labelled offline. `state: observed` does not imply that every optional field is fresh.

## Acceptance, live gates and rollback

Use the authorized isolated LXC and synthetic fixtures for all tests/builds. `CpeSnapshotTest` covers exact identity/query projection, a changed dynamic IP, disabled/configuration gates, strict and future dates, stale identity, mismatch, per-field quality, bridge/unsupported WAN, integer bounds, malformed/duplicate/wrong-device responses, redirect/compression rejection, generic errors and chunked body limits. Controller tests must exercise authentication, each permission, cross-organization/NAS/service scope, active binding and subscription checks, and release/identity change during the read. Record actual commands and results separately; fixtures do not prove real endpoint or device behavior.

Before live enablement, verify the deployed GenieACS version and HTTPS/read-only access policy, exact device model and firmware, cached parameter shape/types/timestamps, stable identity correlation, configured WAN topology and absence of accidental task endpoints. Validate behavior using an explicitly authorized scoped read. These items are gates, not completed device checks. Automatic multi-WAN discovery/selection, Wi-Fi/diagnostic capability and live OLT optics remain outside this slice. Explicit verified binding-scoped WAN selection is supported as described above.

OLT support requires actual model/firmware evidence, matching vendor documentation or MIBs, scoped OLT/PON/ONU identity, and verified optical direction, units, scaling and unavailable-value sentinels. No universal OID, OEM equivalence or optical measurement is inferred from a product family name. This slice adds no OLT connection or write capability. See [OLT-FIXTURES.md](OLT-FIXTURES.md) for the separate fixture-only candidate decoder.

Rollback is to set `MADN_CPE_ENABLED=false` and restore the previous application/configuration version as needed. No business data, device configuration or collector history is changed by the snapshot reader.

Combined application, browser and transport verification is recorded in [M3-ACCEPTANCE.md](M3-ACCEPTANCE.md). Live-device and broader roadmap limits remain as described above.
