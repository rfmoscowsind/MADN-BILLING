# PR #8 — rebased M3.2 integration QA

**Date:** 21 December 2026  
**Branch:** `feat/m3-device-adapter-fixtures-v2-20261221`  
**Code/test head:** `0f90096a60480c5b574955f937a0c7e71efbda34`  
**Base:** cumulative PR #6 head `ed6593662da4e7cbecc47623f53ddb32d76d0b67`

All tests ran in isolated CT157 QA databases. No staging or production database, customer device, payment provider transaction, or production network was used.

## Application regression

| Gate | Result |
|---|---:|
| Full PHP regression | **490 tests / 11,469 assertions** |
| PHP failures / errors / skips | **0 / 0 / 0** |
| Focused CPE + topology regression | Included in full suite |
| Vue typecheck | **PASS** |
| Vite production build | **PASS**, 121 modules |
| npm audit | **0 vulnerabilities** |
| Composer validate | **PASS** |
| Composer platform requirements | **PASS** |
| Composer advisory audit | Not verified; Packagist advisory endpoint timed out from QA network |

The Vite build retains a warning for the 522.54 kB minified JS chunk. This is an optimization/code-splitting follow-up, not a build failure.

## Go collector, NOC, RADIUS and OLT

| Gate | Result |
|---|---:|
| Go race suite | **35 tests PASS / 0 skipped / 0 failed** |
| `go vet ./...` | **PASS** |
| NOC bridge PostgreSQL integration | **PASS** |
| NOC topology batch PostgreSQL integration | **PASS** |
| RADIUS synthetic read-only integration | **PASS** |
| Closed-history integration | **PASS** |
| Retained v1 upgrade integration | **PASS** |
| Retention actual restore/expiry integration | **PASS** |
| Retention bounded-load integration | **PASS** |

The topology batch fixture exercised 256 bindings, 4,096 old records and 512 recent records for two busy synthetic subscribers. The observed ~119 ms result is a fixture integration measurement, not a capacity benchmark.

## Test-fixture corrections

Two RADIUS source test fixtures now provide the required `Acct-Session-Id` column in accordance with the official FreeRADIUS PostgreSQL schema.

The disposable telemetry writer role is constrained to:
- SELECT/INSERT/UPDATE for normal collector tables.
- UPDATE only on mutable `history_runs` cursor/progress columns.
- INSERT (not UPDATE/DELETE) on `closed_session_evidence`.
- No DELETE on observation or evidence tables.

The read-only telemetry and RADIUS identities are separate peer-mapped roles. This was a fresh socket-only PostgreSQL 17 test cluster on CT157 (port 55459); the existing QA evidence databases on port 5432 were preserved unchanged.

## Live-device boundary

These results verify code, fixtures, SQL behavior and synthetic integration only.

- No live OLT SNMP polling or exact firmware/MIB/OID validation was performed.
- No live CPE/GenieACS binding or parameter refresh was performed.
- No device configuration writes, provisioning, customer-network changes or production actions were performed.
- The current CPE profile registry remains binding/model/firmware scoped; live bindings and exact current firmware evidence are still required before enabling a profile.
- OLT fixture decoders remain fixture-only until an independently authorized bounded read-only sample proves exact model, firmware, OID/index, unit, direction and sentinel mapping.

## Remaining review gates

1. Reviewer approval of PR #8 and the parent stack.
2. Independently approved live CPE/OLT read-only evidence.
3. Independent CHR REST active-session cross-check (separate pending operator gate).
4. Production merchant credentials/callback, customer mapping and pilot/cutover approval remain separate from this PR.

No GitHub Actions were used.
