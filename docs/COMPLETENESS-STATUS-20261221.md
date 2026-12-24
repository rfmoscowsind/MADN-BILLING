# MADN-BILLING V2 — current completeness status

**Updated:** 21 December 2026  
**Development PR:** [#6](https://github.com/rfmoscowsind/MADN-BILLING/pull/6) — draft, open, not merged  
**Development branch:** `feat/m3-topology-telemetry`  
**Active staging application:** `e6d621cbcc721a9ddecea82287c597c2d8d9b463`  
**Staging NOC/collector binary:** built from `a57079abf6bb7f2ac59d050a3a987eb74aa49f8a`; collector source is unchanged by the e6 application-only fix.

This page supersedes older status statements in the historical implementation checkpoint. It does not authorize production cutover, real-money collection, customer provisioning, or live device changes.

## Current delivery status

The integrated M0–M3.1 application candidate has passed its recorded isolated QA and is deployed to private staging. The remaining gaps are provider credential hygiene, independently approved live-device checks, CPE/OLT and GIS/PON live acceptance, and final production review.

| Area | Current result | Boundary |
|---|---|---|
| M0 Foundation / identity / RBAC | QA verified | Production registration and owner recovery remain controlled |
| M1.1 Customer / subscription | QA verified | No real-customer migration |
| M1.2 Billing engine | QA verified | Scheduler remains disabled in staging |
| M1.3 Payment / finance | QA verified; TriPay sandbox verified | No production merchant or real-money transaction |
| M2.1 NAS / IPAM | QA verified | Live external occupancy and device acceptance remain separate |
| M2.2 AAA / provisioning | QA verified; schema deployed | Staging FreeRADIUS is inactive; live authentication/provisioning is gated |
| M2.3 Import / migration | QA verified in isolated rehearsal | Production source mapping and owner reconciliation remain open |
| M3.1 Timescale / collector | QA and isolated RADIUS lab verified | CHR active-session cross-source approval remains open |
| M3.2 CPE / OLT | Fixture QA only | No live CPE binding or OLT adapter acceptance |
| M3.3 GIS / PON | Isolated QA verified | No live OLT/PON telemetry or production topology correlation |

## Final QA evidence

- Integrated application regression: **477 tests / 11,341 assertions**.
- OpenAPI/HTTP contract: **4,853 response validations**, 172 operations, all 52 V2 success cases.
- Browser acceptance: **54 scenarios**; private staging browser smoke: **8/8**.
- Go race suite: **32 top-level tests**, no failures, skips, or race findings.
- Representative synthetic telemetry workload: **181 polls × 5,000 sessions = 905,000 samples**, 181 committed replays, zero missing samples/polls, and empty final spool. Ingest p95 was 527.520 ms. This finite synthetic gate is not a production capacity guarantee for 5,000 subscribers.
- Core staging migration: **25 → 42**; original data, owner/RBAC and grants preserved.
- AAA staging migration: **10 → 12 tables**; original data and ACLs preserved; authentication daemon intentionally inactive.
- Actual staging application browser smoke: **8/8**; secure session, CSRF, desktop/mobile navigation, dark-mode persistence, logout and session revocation verified.
- Staging FPM NOC reader: verified TLS and SELECT-only access; empty telemetry correctly returns missing/unknown.

## Active staging configuration

Staging is `APP_ENV=staging`, `APP_DEBUG=false`, with 42 core migrations, 12 AAA tables, TimescaleDB 2.32.3/schema v3, and read-only NOC access.

The following remain disabled: billing scheduler, public registration, network discovery, provisioning, CPE control, and provider-reversal resolution.

TriPay is **enabled in sandbox mode only**, with BRIVA configured. Sandbox create/detail/callback/replay/reversal fail-closed cases were exercised against synthetic staging invoices. The create payload fix in commit `e6d621c` sends JSON rather than form-encoded nested `order_items`. Current public callback smoke rejected GET with 405 and a synthetic invalid-signature POST with 403, without issuing a session cookie. No valid callback or payment was generated during the 21 December audit. Credential rotation has not been independently confirmed; treat the sandbox credentials as requiring secure rotation before any production use. No secret values belong in this repository.

## M3.1 RADIUS lab closeout

Two isolated synthetic PPPoE sessions completed CHAP, Accounting Start, Interim, Stop and reconnect. Client TX/RX matched RADIUS input/output counters exactly. The collector retained four samples over two distinct session keys; active polling showed one session, and the final post-stop poll showed zero.

Closed-history synchronization now completes with two closed-session evidence rows. Replaying the same history run ID does not add duplicate evidence. The earlier failure was a missing least-privilege grant in the isolated QA telemetry destination; the writer received only the required history SELECT/INSERT/UPDATE and closed-evidence INSERT privileges. No DELETE or evidence-update rights were granted. Synthetic test credentials and peers were removed; both accounting rows are closed.

## Remaining gates

1. **CHR REST active-session comparison:** the earlier connectivity/security check passed but observed zero active sessions. A simultaneous comparison against a synthetic active PPPoE session still requires an independent per-task operator gate. Do not self-approve or bypass the gate.
2. **TriPay production readiness:** securely rotate and verify credentials, then separately review production merchant/callback configuration, reconciliation and finance operations. Sandbox success is not production acceptance.
3. **M3.2 CPE/OLT:** the current PR contains binding-scoped CPE profile support and fixture-only GLOBAL/HSGQ decoders. The tests are not live NBI/OLT evidence. Obtain independently authorized exact model/firmware/WAN-path and OLT index/unit/direction evidence before enabling any live reader.
4. **M3.3 GIS/PON:** isolated topology, splitter capacity, manual observations and optical scenarios pass their QA. Live OLT/PON/ODC/ODP evidence and service correlation remain separate.
5. **Production AAA / IPoE / IPv6 / provisioning:** real CHR authentication precedence, Reject-vs-unavailable behavior, walled-garden restrictions, IPoE trusted-circuit enforcement and IPv6 delivery remain gated by device-specific acceptance.
6. **Legacy import:** source snapshot, customer/product mapping, ownership corroboration, commercial sign-off and reconciliation must be approved before any real import.
7. **Production pilot/cutover:** owner/reviewer acceptance and a separately approved pilot remain mandatory.

## Stacked pull requests

- [PR #5 — M3.3 GIS/PON](https://github.com/rfmoscowsind/MADN-BILLING/pull/5) remains a draft stacked on the earlier GIS base.
- [PR #6 — cumulative M0–M3.1](https://github.com/rfmoscowsind/MADN-BILLING/pull/6) remains a draft, open and unmerged.
- [PR #7 — M3.2 CPE/OLT](https://github.com/rfmoscowsind/MADN-BILLING/pull/7) remains a draft based on an older PR #6 point; it is six commits behind the current cumulative PR #6 base and must be rebased/reconciled before merge.

GitHub Actions are intentionally not used; build and QA evidence comes from the authorized isolated LXC/lab. Private release manifests, credentials, customer data, device inventories and raw evidence remain outside the public repository.

## M4 software slices merged (2026-12-23)

Merged into `release/v3-software-20261222` at head `7f2f489` (PR #10 draft; not deployed):
- M4.1 helpdesk & notifications (`docs/HELPDESK-NOTIFICATIONS.md`), ticket attachments (private disk, magic-byte allowlist, `helpdesk.internal` gate), work orders & assets (`docs/WORK-ORDERS-ASSETS.md`).
- M4.2 smart DNS (`docs/SMART-DNS.md`), portal booster & diagnostics (`docs/BOOSTERS-DIAGNOSTICS.md`).
- M4.3 hotspot vouchers & trial (`docs/HOTSPOT-VOUCHERS.md`).
- Contract: all 237 routes declared in `contracts/openapi.yaml`; validator checked 5,288 captured responses with 0 failures.

Still open, not claimed by these slices:
- Android client (`mobile/`), diagnostics optics read (requires authorized OLT/ACS adapter invocation), external notification senders (FCM/email/WA recorded as `skipped`; no sender configured), hotspot NAS/queue enforcement (recorded grants only).
- All production gates listed under "Remaining gates" above remain unchanged and unapproved.

## Portal completion and M5 readiness (2026-12-23)

- Portal customer chat (`docs/HELPDESK-NOTIFICATIONS.md` Portal customer chat), portal in-app notification inbox (`docs/API.md` Portal notification inbox), portal smart DNS selection (`docs/SMART-DNS.md` Portal DNS selection) and matching Vue screens in `resources/js/PortalWorkspace.vue` are merged at head `99e59ac`.
- Contract coverage: all 245 declared routes exercised by capture (`unobserved_operations: []`), 5,412 responses validated with 0 failures; the only `unverified_new_operations` entry is the NOC rollup endpoint whose test needs the compiled Go bridge.
- `docs/M5-READINESS.md` records the offline security scan (431 tracked files, 0 secret hits) and an executed CT157 backup/restore drill (93 tables, 0 row-count mismatches, HelpdeskTest green on the restored database). Capacity benchmark and production migration/cutover stay explicit owner gates; no capacity number is claimed.
- Still open: diagnostics optics read (in progress), external notification senders (in progress), NOC bridge test env (in progress), Android client plan (in progress).

