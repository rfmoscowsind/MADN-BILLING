# M5 readiness: security review, backup restore, capacity and staged migration

Status date: 2026-12-23. Scope: CT157 (isolated QA container) only. No production data, device, or payment was touched.

## Security review (offline evidence)

| Check | Command / source | Result |
|---|---|---|
| Secret scan of tracked files | Python scan over `git ls-files` (private keys, `cfk_*`, `sk-*`, `ghp_*`, `AKIA*`, Tripay keys, `APP_KEY=base64:...`) | 431 tracked files, 0 hits |
| Contract conformance | `tests/Contract/validate.mjs` with Ajv runtime over full capture | see latest report in PR #10 (0 failures, 0 missing routes) |
| Object scope / permission guards | Feature suites: `PortalTicketDnsTest`, `HelpdeskTest`, `HelpdeskAttachmentTest`, `SmartDnsTest`, `BoosterDiagnosticTest`, `HotspotVoucherTest`, `WorkOrderAssetTest`, `NotificationTest` | all green as of head `fd2a1b6` |
| Attachment handling | `docs/HELPDESK-NOTIFICATIONS.md`, `TicketAttachmentTest` | magic-byte allowlist, private disk, `nosniff`, `no-store`, `helpdesk.internal` gate |
| Portal isolation | all portal endpoints use `PortalAccess::binding` / owned-subscription checks; cross-customer 404 covered by tests | green |
| Credentials | No secrets in repo; runtime env only; contract capture lives in 0700/0600 private dirs outside the checkout | confirmed |

Residual security items that are deployment decisions, not code gaps: TLS termination at NPM, session cookie flags, rate-limit tuning per environment, OLT/ACS facade credentials and SNMPv3 identities.

## Backup / restore drill (executed on CT157, 2026-12-23)

1. `pg_dump -h /var/run/postgresql -d madn_test -Fc -f /tmp/backup-drill/madn_test.dump` -> 362,769 bytes.
2. `createdb -O madnqa madn_restore_drill`; `pg_restore --no-owner --no-privileges --exit-on-error` -> exit 0.
3. Row-count comparison over all 93 user tables (`pg_stat_user_tables`): `tables_src 93 tables_restored 93 mismatched 0`.
4. Application check against the restored database (`DB_DATABASE=madn_restore_drill`): `HelpdeskTest` -> `OK (4 tests, 69 assertions)`.
   Tests that assert the literal database name `madn_test` (e.g. `PortalTicketDnsTest`) must be run against `madn_test`; that assertion is intentional guard against pointing tests at a real DB.
5. Drill artifacts (`madn_restore_drill`, dump file) were dropped/removed immediately after verification.

This proves the application dump/restore mechanics on the QA database. It is not a production RPO/RTO measurement: production backup targets, WAL/PITR, offsite copy, and independent AAA/telemetry backup remain owner/deployment gates.

## Capacity benchmark

Not measured here. CT157 is a small QA container and its numbers would not represent production. Per `docs/ROADMAP.md` the capacity gate needs representative workload and target growth measured on staging/lab: p95/p99 latency, CPU/RAM, storage IOPS, DB pool waits, queue age, collector jitter and missingness. No capacity number is claimed in this document or in the PR.

## Staged migration

Existing code and rehearsals: `docs/LEGACY-IMPORT.md`, `docs/LEGACY-REHEARSAL.md`, `LegacyImportController`, `tests/Feature/LegacyImportTest.php`. Required before cutover (owner): source snapshot, mapping with counts/balances, synthetic rehearsal sign-off, shadow read, verified backup/rollback, pilot cohort and explicit approval. Production AAA/IPoE/IPv6/provisioning gates remain as listed in `docs/COMPLETENESS-STATUS-20261221.md`.
