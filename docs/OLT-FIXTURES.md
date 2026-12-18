# M3.2 — Offline OLT candidate decoders

PRD R06. The Go collector has a pure fixture decoder for candidate GLOBAL
V1600GS and HSGQ G01ID SNMP inventory layouts. This is **fixture-only**: not an
SNMP client, CLI implementation, calibrated optical adapter or live acceptance.

Input: a trusted fixture target (organization, OLT UUID, PON, ONU, exact
expected OLT model/firmware, expected ONU serial), matching fixture scope and
model/firmware, explicit source observation time and bounded OID/value rows.
Use synthetic identities and inputs only in the repository. The decoder checks
exact OID and index, rejects duplicate, foreign, oversized or malformed rows,
and checks serial correlation and timestamp freshness before returning
candidate vendor/model/software values. The output has no serial field, OID
keys or raw-varbind collection; only bounded candidate metadata is returned.
Successful observations carry source=fixture_only. Missing, invalid, stale or
different identity data does not produce an online/offline conclusion.

Candidate layouts (not certified vendor MIB definitions):

| Model | Inventory layout | Supported index in this fixture |
| --- | --- | --- |
| GLOBAL V1600GS | enterprise 37950 status/inventory table | PON 1, exact ONU index |
| HSGQ G01ID | enterprise 50224 inventory/status table | PON 1, candidate offset plus ONU ID |

The 1..255 ONU bound is a fixture input limit, not a hardware capacity
specification. No assumption is made about additional PONs, OEM equivalence,
other hardware or firmware. The TTL is supplied by the fixture caller,
bounded to 1 second..1 hour; it is not a proposed production polling interval.

Status enums, distance scale, optical units/scaling and unavailable-value
sentinels have not been independently established. Status, distance and all
three optical measurements stay null, including a raw zero. For GLOBAL,
candidate TX/RX columns may be present but are unverified. HSGQ optical OIDs
are unsupported in this decoder; no raw CLI transcript or text parser is
invented. The contract distinguishes ONU RX downstream, ONU TX upstream, and
OLT RX per ONU. There is no device time reconstructed from collection time.

Integration boundary: a future authorized reader must verify the current
model/firmware, exact per-PON index mapping, read-only access and optical
scale/direction/sentinels against trusted device evidence before it can
produce live observations. Correlate separately to a current, confirmed
organization/service binding and saved topology revision. Never pass a
fixture_only candidate to a live NOC/GIS incident or use it to overwrite
manual OPM. No runtime route, collector polling, database schema, device
configuration or deployment is added by this slice. Removing the decoder is
sufficient rollback; no persistent state exists.

Tests: run the CPE feature suites and TestOLTFixture Go tests in the
authorized isolated LXC, with synthetic data. This documentation does not
assert live compatibility.
