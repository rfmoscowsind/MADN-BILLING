#!/usr/bin/env python3
"""Isolated BILLINGNEW copy rehearsal, with private evidence and actual restores.

No source database connection; no application HTTP server; never drops a database.
Run only in an authorized LXC. Requires PostgreSQL client tools and PHP dependencies.
"""
import argparse
import datetime
from decimal import Decimal
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
from zoneinfo import ZoneInfo


def require(condition, code):
    if not condition:
        raise RuntimeError(code)


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result, "duplicate_json_key")
        result[key] = value
    return result


def exact_decimals(value):
    if isinstance(value, Decimal):
        require(value.is_finite(), "nonfinite_decimal")
        return format(value, "f")
    if isinstance(value, list):
        return [exact_decimals(item) for item in value]
    if isinstance(value, dict):
        return {key: exact_decimals(item) for key, item in value.items()}
    return value


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--app", required=True, type=Path)
    parser.add_argument("--environment", required=True, type=Path)
    parser.add_argument("--source", required=True, type=Path)
    parser.add_argument("--source-sha256", required=True)
    parser.add_argument("--cutoff", required=True)
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--database-tag", default="v2", help="New isolated database tag, lowercase letters/digits/underscore; existing databases are never overwritten")
    parser.add_argument("--database-admin", help="Authorized local cluster owner role for CREATE DATABASE only; application role privileges are not changed")
    parser.add_argument("--resume-prepared", action="store_true", help="Resume only when the rehearsal DB exactly matches the saved pre-import baseline and both restore targets are still empty")
    parser.add_argument("--php-runner", type=Path, default=Path(__file__).with_name("billingnew_rehearsal.php"))
    args = parser.parse_args()
    require(re.fullmatch(r"[a-z][a-z0-9_]{0,20}", args.database_tag) is not None, "invalid_isolated_database_tag")
    databases = tuple("madn_legacy_" + args.database_tag + "_" + suffix for suffix in ("rehearsal", "restored", "rollback"))
    os.umask(0o077)
    app = args.app.resolve(strict=True)
    source_path = args.source.resolve(strict=True)
    env_path = args.environment.resolve(strict=True)
    output = args.output.absolute()
    require(re.fullmatch(r"[a-f0-9]{64}", args.source_sha256) is not None, "source_hash_required")
    require(not output.is_symlink() and (output.is_dir() if args.resume_prepared else not output.exists()), "new_or_explicit_prepared_output_required")
    require(output.parent.is_dir() and output.parent.stat().st_mode & 0o077 == 0, "private_output_parent_required")
    require(not output.resolve().is_relative_to(app), "output_must_be_outside_checkout")
    for path in (source_path, env_path):
        require(path.is_file() and path.stat().st_mode & 0o077 == 0, "private_input_required")
    raw = source_path.read_bytes()
    require(len(raw) <= 8 * 1024 * 1024 and hashlib.sha256(raw).hexdigest() == args.source_sha256, "source_hash_or_size_mismatch")
    cutoff = datetime.date.fromisoformat(args.cutoff)
    require(cutoff <= datetime.datetime.now(ZoneInfo("Asia/Jakarta")).date(), "future_cutoff")
    decoded = json.loads(raw, parse_float=Decimal, parse_constant=lambda _: (_ for _ in ()).throw(ValueError("invalid_json_constant")), object_pairs_hook=unique_object)
    normalized = exact_decimals(decoded)
    require(normalized.get("format") == "billingnew-readonly-source-v1", "unsupported_source_format")
    # JSON integer money is already exact; normalize its representation as well.
    # Identifiers and independent count controls retain their integer types.
    for collection, field in (("packages", "harga"), ("invoices", "amount")):
        for row in normalized[collection]:
            if isinstance(row[field], int) and not isinstance(row[field], bool):
                row[field] = str(row[field])
    if isinstance(normalized["controls"]["opening_idr"], int) and not isinstance(normalized["controls"]["opening_idr"], bool):
        normalized["controls"]["opening_idr"] = str(normalized["controls"]["opening_idr"])
    env = {**os.environ, **{key: str(value) for key, value in json.loads(env_path.read_text()).items()}}
    require(env.get("APP_ENV") == "testing" and env.get("DB_CONNECTION") == "pgsql" and env.get("DB_HOST", "").startswith("/"), "testing_socket_environment_required")
    if args.resume_prepared:
        require(output.stat().st_mode & 0o077 == 0, "private_resume_output_required")
    else:
        output.mkdir(mode=0o700)

    def source_manifest():
        paths = [app / "composer.lock"]
        for root in ("app", "routes", "config", "database/migrations"):
            paths += sorted((app / root).rglob("*.php"))
        paths = sorted(set(paths))
        return {str(path.relative_to(app)): hashlib.sha256(path.read_bytes()).hexdigest() for path in paths}

    candidate = source_manifest()
    candidate_digest = hashlib.sha256(json.dumps(candidate, sort_keys=True, separators=(",", ":")).encode()).hexdigest()
    helpers = {"python": hashlib.sha256(Path(__file__).read_bytes()).hexdigest(),
        "php": hashlib.sha256(args.php_runner.resolve(strict=True).read_bytes()).hexdigest()}

    def write(name, value):
        with (output / name).open("x") as handle:
            json.dump(value, handle, ensure_ascii=False, sort_keys=True, indent=2)
            handle.write("\n")

    if args.resume_prepared:
        previous = json.loads((output / "rehearsal-control.json").read_text())
        require(previous["raw_snapshot_sha256"] == args.source_sha256 and previous["cutoff_on"] == args.cutoff
            and previous["databases"] == list(databases) and previous["application_manifest_sha256"] == candidate_digest
            and previous["rehearsal_helpers_sha256"] == helpers,
            "resume_source_candidate_database_or_cutoff_mismatch")
    else:
        write("decimal-input.json", normalized)
        write("rehearsal-control.json", {"raw_snapshot_sha256": args.source_sha256, "raw_snapshot_bytes": len(raw), "cutoff_on": args.cutoff,
            "databases": databases, "application_manifest_sha256": candidate_digest,
            "rehearsal_helpers_sha256": helpers,
            "decimal_conversion": "JSON decimal lexemes retained as strings; fractional IDR must be rejected", "production_ready": False})
        write("application-source-manifest.json", candidate)
    env.update({"APP_ENV": "testing", "APP_DEBUG": "false", "DB_URL": "", "APP_URL": "http://localhost",
        "APP_CONFIG_CACHE": str(output / "unused-config-cache.php"), "APP_ROUTES_CACHE": str(output / "unused-routes-cache.php"),
        "CACHE_STORE": "array", "SESSION_DRIVER": "array", "QUEUE_CONNECTION": "database", "MAIL_MAILER": "array",
        "MADN_PROVISIONING_ENABLED": "false", "MADN_NETWORK_DISCOVERY_ENABLED": "false", "MADN_BILLING_SCHEDULER_ENABLED": "false",
        "TRIPAY_ENABLED": "false", "TRIPAY_REVERSAL_RESOLUTION_ENABLED": "false", "MADN_NOC_ENABLED": "false", "MADN_CPE_ENABLED": "false",
        "MADN_NAS_TARGETS_JSON": "{}", "MADN_ACS_READ_JSON": "{}", "MADN_CPE_PROFILES_JSON": "{}"})
    for key in list(env):
        if key.endswith("_DSN") or key in ("TRIPAY_API_KEY", "TRIPAY_PRIVATE_KEY"):
            env[key] = ""
    env.update({"PGHOST": env["DB_HOST"], "PGPORT": env["DB_PORT"], "PGUSER": env["DB_USERNAME"], "PGPASSWORD": env.get("DB_PASSWORD", ""), "PGSSLMODE": "disable"})

    def run(name, command, database=databases[0], json_result=False):
        local_env = {**env, "DB_DATABASE": database, "AAA_DB_DATABASE": database, "AAA_DB_HOST": env["DB_HOST"], "AAA_DB_PORT": env["DB_PORT"], "AAA_DB_USERNAME": env["DB_USERNAME"], "AAA_DB_PASSWORD": env.get("DB_PASSWORD", "")}
        result = subprocess.run(command, env=local_env, cwd=app, capture_output=True, timeout=180)
        with (output / (("resume-" if args.resume_prepared else "") + name + ".log")).open("xb") as handle:
            handle.write(result.stdout + b"\nSTDERR\n" + result.stderr)
        print(json.dumps({"step": name, "exit_code": result.returncode}), flush=True)
        require(result.returncode == 0, "step_failed_" + name)
        return json.loads(result.stdout) if json_result else result.stdout.decode().strip()

    database_literals = ",".join("'" + name + "'" for name in databases)
    existing = run("database-ownership-preflight", ["psql", "--no-password", "-d", "postgres", "-Atqc",
        "SELECT datname FROM pg_database WHERE datname IN (" + database_literals + ") ORDER BY datname"])
    if args.resume_prepared:
        require(set(existing.splitlines()) == set(databases), "resume_requires_all_owned_databases")
    else:
        require(existing == "", "refuse_preexisting_rehearsal_database")
        for database in databases:
            create = ["createdb", "--no-password", "--template=template0", "--owner=" + env["DB_USERNAME"]]
            if args.database_admin:
                require(re.fullmatch(r"[a-z_][a-z0-9_]*", args.database_admin) is not None, "invalid_admin_role")
                create += ["--username=" + args.database_admin]
            run("create-" + database, create + [database], database)
        run("migrate-isolated", ["php", str(app / "artisan"), "migrate", "--force", "--no-interaction"])
    command = ["php", str(args.php_runner.resolve(strict=True))]

    def phase(name, action, database=databases[0]):
        value = run(name, command + [action, str(app), str(output)], database, json_result=True)
        write(name + ".json", value)
        return value

    if args.resume_prepared:
        prepared = json.loads((output / "prepare.json").read_text())
        baseline = json.loads((output / "baseline-inspect.json").read_text())
        require(phase("resume-baseline-check", "inspect") == baseline and (output / "pre-import.dump").is_file(), "resume_database_must_match_pre_import_snapshot")
        for index, database in enumerate(databases[1:]):
            require(phase("resume-empty-target-" + str(index), "inspect", database)["counts"] == [], "resume_restore_target_not_empty")
    else:
        prepared = phase("prepare", "prepare")
        baseline = phase("baseline-inspect", "inspect")
        run("backup-pre-import", ["pg_dump", "--no-password", "--format=custom", "--no-owner", "--no-acl", "--file=" + str(output / "pre-import.dump"), databases[0]])
    imported = phase("import", "import")
    populated = phase("populated-inspect", "inspect")
    run("backup-populated", ["pg_dump", "--no-password", "--format=custom", "--no-owner", "--no-acl", "--file=" + str(output / "populated.dump"), databases[0]])
    run("restore-populated", ["pg_restore", "--no-password", "--exit-on-error", "--no-owner", "--no-acl", "--dbname=" + databases[1], str(output / "populated.dump")], databases[1])
    restored = phase("restored-inspect", "inspect", databases[1])
    require(populated == restored, "populated_restore_mismatch")
    phase("restored-replay", "replay", databases[1])
    replayed = phase("restored-replay-inspect", "inspect", databases[1])
    require(restored == replayed, "restored_replay_changed_database")
    run("restore-pre-import-rollback", ["pg_restore", "--no-password", "--exit-on-error", "--no-owner", "--no-acl", "--dbname=" + databases[2], str(output / "pre-import.dump")], databases[2])
    rolled_back = phase("rollback-inspect", "inspect", databases[2])
    require(baseline == rolled_back, "pre_import_restore_mismatch")
    require(hashlib.sha256(source_path.read_bytes()).hexdigest() == args.source_sha256, "source_changed_during_rehearsal")
    require(source_manifest() == candidate, "application_changed_during_rehearsal")
    require(helpers == {"python": hashlib.sha256(Path(__file__).read_bytes()).hexdigest(),
        "php": hashlib.sha256(args.php_runner.resolve(strict=True).read_bytes()).hexdigest()}, "helpers_changed_during_rehearsal")
    report = {"source_sha256": args.source_sha256, "source_bytes": len(raw), "source_unchanged": True,
        "application_manifest_sha256": candidate_digest, "application_unchanged": True, "databases": databases,
        "rehearsal_helpers_sha256": helpers,
        "prepared": prepared, "imported": imported, "database_counts": populated["counts"],
        "populated_data_sha256": populated["data_sha256"], "schema_sha256": populated["schema_sha256"], "sequences_sha256": populated["sequences_sha256"],
        "baseline_data_sha256": baseline["data_sha256"], "populated_restore_identical": True, "restored_replay_identical": True,
        "pre_import_rollback_identical": True, "backup_sha256": {name: hashlib.sha256((output / name).read_bytes()).hexdigest() for name in ("pre-import.dump", "populated.dump")},
        "production_ready": False, "production_blockers": ["explicit_customer_grouping_segment_and_site_review", "commercial_billing_speed_installation_policy_mapping", "static_access_adapter_mapping", "contact_quarantine_review", "fresh_network_binding_and_live_verification", "final_owner_production_cutover_approval"]}
    write("result.json", report)
    print(json.dumps({"result": "rehearsal_and_actual_restores_verified", "source_sha256": args.source_sha256,
        "services": imported["counts"]["services"], "opening_idr": imported["counts"]["opening_idr"],
        "batches": len(imported["batches"]), "side_effect_rows": imported["side_effect_rows"],
        "populated_restore_identical": True, "restored_replay_identical": True, "pre_import_rollback_identical": True, "production_ready": False}), flush=True)


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        # Keep subprocess exceptions and source data out of chat/terminal output.
        print(json.dumps({"result": "failed", "failure_type": type(error).__name__, "evidence": "Inspect the private step logs; retained databases and snapshots are not deleted."}), file=sys.stderr)
        sys.exit(1)
