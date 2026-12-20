# BILLINGNEW copy rehearsal and restore procedure

This procedure exercises the existing source adapter and import controller against a private, consistent, read-only source copy. It creates a separate PostgreSQL application database, stages bounded batches, commits inventory and opening receivables, replays the operations, and restores both the populated backup and the pre-import backup into separate empty databases. It never connects to the source database, starts an application server, adopts a network identity, creates a receipt, or approves a production cutover.

The executable helpers are `tests/Rehearsal/run_billingnew_rehearsal.py` and `tests/Rehearsal/billingnew_rehearsal.php`. Run them only in an authorized isolated LXC with the application's installed PHP dependencies and PostgreSQL client tools. Keep source, environment configuration, generated batches, quarantine reports, backups, and all evidence outside the public checkout.

## Inputs and isolation

The source JSON format is `billingnew-readonly-source-v1`. It contains a consistent `customers` collection with the approved source columns, a `packages` collection with `id`, `nama_paket`, and `harga`, an `invoices` collection with the whitelisted adapter columns, and independently obtained `controls`. The controls cover source customer count, nondeleted count, supported count, unsupported static count, pending invoice count, opening principal, source payment count, and unresolved gateway count. The exact approved source bytes must match the operator-supplied SHA-256 before any database work.

The environment JSON supplies the existing isolated application environment, including a Unix-socket PostgreSQL connection. It must be private and use `APP_ENV=testing` with `DB_CONNECTION=pgsql`. The runner disables provisioning, discovery, billing scheduling, payment gateway access, NOC, CPE operations, and configured remote targets. The PHP phase checks these conditions again and refuses other database names or TCP connections.

The default `--database-tag v2` creates the following three target databases. Supply a new explicit tag for a later candidate; the runner accepts only a bounded lowercase tag under the `madn_legacy_` prefix. This allows a new rehearsal without removing historical evidence or reusing a populated target.

| Database | Purpose |
| --- | --- |
| `madn_legacy_v2_rehearsal` | New application schema, rehearsal catalog, staged/committed source copy |
| `madn_legacy_v2_restored` | Actual restore of the populated backup, followed by durable replay |
| `madn_legacy_v2_rollback` | Actual restore of the pre-import backup |

An ordinary run refuses any pre-existing database with these names. The runner never drops a database. If the application role lacks `CREATEDB`, an explicitly authorized local cluster owner may be supplied with `--database-admin`; that role creates only these new databases with the application role as their owner. Application-role privileges are not broadened. Check available disk capacity and resource ownership before starting.

## Normalization and explicit review boundaries

JSON decimal amounts are parsed using Python `Decimal` and passed to PHP as exact decimal strings. The source adapter accepts integer IDR and zero decimal fractions only; fractional or unbounded prices stop preparation. IDs and count controls remain integers. The original source copy is never edited, and its checksum is verified again after the restore gates. The runner also records the PHP application/configuration/routes/migration files and Composer lock in a private digest manifest; a changed application fails the final gate.

The canonical `reviewBillingNew` endpoint first examines all original source customer rows, including deleted/static rows and unnormalized contacts, with no invented segment or address. Its private readiness report must retain the missing-field blockers. A second readiness report verifies only the explicitly labeled rehearsal mapping below. Passing the second report does not validate the missing source facts or authorize production import.

Deleted source records and unsupported static services receive explicit exclusion reasons. Paid invoices are recorded as excluded history and never become opening balances or synthetic payments. Pending invoices must link to supported services, have zero active paid receipts, and match independent pending count and principal controls. An unresolved gateway count blocks preparation.

For contacts, only the application's documented phone normalization is used. Invalid phone or email values become null **only in the rehearsal copy**, with the source key and reason retained in the private quarantine report. The original value remains in the untouched source copy. No contacts are merged and no portal ownership is inferred.

Where the source lacks reliable commercial or location fields, this helper deliberately exercises an **unverified rehearsal mapping**:

- Customer segment uses a marked rehearsal placeholder. Site label/address explicitly say unverified. Account grouping remains unapproved; one source service remains one account/location/service.
- Catalog entries are named `REHEARSAL ONLY`, are unavailable for new subscriptions, and use the exact source price for arithmetic comparison. Billing mode, speed, installation charge, and installation timing are declared placeholders in the private review manifest. Placeholder speed is never sent to a device.
- Product IDs belong only to the isolated rehearsal organization. The source label includes `billingnew-rehearsal`; these batches are unsuitable for production import.
- Every imported service remains `legacy_unbound` with no activation timestamp, billing account, installation order, network intent, checkout, payment, or customer-portal binding.

These placeholders make the inventory/ledger pipeline testable while keeping the missing business decisions visible. They are not approved customer facts or commercial terms. A real pilot requires explicit reviewed segment, grouping, site, product, billing, speed, installation, ownership, and network mappings. Static services need their supported import/adoption path and verified address ownership; they must not be relabeled IPoE.

## Execution

Use absolute private paths, a new output directory whose parent is mode `0700`, and source/environment files that are mode `0600`. Supply the actual agreed WIB cutoff and approved source hash. For example:

```sh
python3 tests/Rehearsal/run_billingnew_rehearsal.py \
  --app /isolated/app \
  --environment /private/rehearsal-environment.json \
  --source /private/approved-source.json \
  --source-sha256 "$APPROVED_SOURCE_SHA256" \
  --cutoff "$APPROVED_WIB_CUTOFF" \
  --database-tag v2 \
  --output /private/new-rehearsal-evidence \
  --database-admin "$AUTHORIZED_LOCAL_CLUSTER_OWNER"
```

Omit `--database-admin` when the application role is already explicitly authorized to create these isolated databases. Do not paste the environment file, source, batch bodies, or raw exception logs into chat, memory, PRs, or public issues.

The Python runner prints only step names, exit codes, and the final aggregate verdict. PHP exceptions can contain source values; their full details go only to private failure logs. A failure preserves all databases, copies, backups, and earlier evidence for diagnosis. A success writes `result.json` last.

`--resume-prepared` is deliberately narrow: it is permitted only when the rehearsal database exactly matches the saved pre-import baseline and both restore targets are still empty. It does not resume a partially committed import or overwrite a populated restore target. Later recovery must use the preserved evidence and a controlled operator continuation, or a separately isolated new rehearsal. Do not delete a populated database merely to make the runner accept another attempt.

## What the gate proves

The helper bootstraps Laravel with a synthetic operator belonging to the isolated organization, then invokes the actual `LegacyImportController` methods. It exercises the same permission checks, adapter validation, digest, conflict detection, organization lock, atomic commit, durable source-key mapping, and reconciliation logic. It does not claim to test browser authentication or network delivery; those are separate acceptance gates.

The offline `BillingNewBatchPlanner` produces bounded files and a manifest. Before each stage, the runner verifies the file hash, byte count, and expected totals. It checks stage replay returns the original batch and digest. Commit replay must leave all database contents and sequences unchanged. Reconciliation must report integrity and no ledger/mapping conflict; its cutover blockers are summarized separately.

After import, the gate verifies row counts and exact opening principal, all services' unbound status, and zero side-effect rows. It takes a PostgreSQL custom-format backup and restores it to the separate empty database. It compares:

- Row counts and deterministic content hashes across every public application table, including private customer values that are hashed locally and never emitted.
- Column definitions, constraints, indexes, triggers, and relation owners/grants. CHECK expressions and partial-index predicates use PostgreSQL's planner-normalized expression output from `EXPLAIN`, without executing rows. This avoids treating harmless dump/reparse changes in array casts or parentheses as schema drift; the full remaining index definition, uniqueness/readiness/validity flags, and constraint validation/deferrability are still compared.
- Sequence state, so restored writes cannot reuse already allocated identifiers.

It then replays stage and commit against the restored database and proves the fingerprints remain unchanged. Finally, it restores the pre-import backup into the rollback database and compares it with the recorded baseline. This is an actual restore exercise, not an inspection of backup filenames or a destructive production rollback.

## Private evidence and release decisions

Retain `result.json`, source hash, exact source-cutoff evidence, decimal-normalized input, quarantine report, catalog mappings, normalized snapshot, batch manifest/files, per-phase logs, baseline/populated/restored fingerprints, and both dump files with their hashes. Restrict the evidence directory to the authorized operator and preserve it under the project's agreed retention policy. Verify recovery before any later cleanup.

The rehearsal result always records `production_ready: false`. Counts and successful restores alone cannot approve production. Before a pilot, close the reviewed mapping/contact/static-access issues, reconcile any newly pending invoices or gateway transactions at the actual cutover cutoff, verify fresh live ownership/binding, rehearse the final migration build, and obtain the required final owner approval. Keep the old billing stop point and a verified rollback decision explicit; do not infer that the rehearsal stopped old billing or changed customer access.
