<?php

// Operator rehearsal only. The Python companion creates isolated databases and
// converts JSON decimal lexemes to strings without binary floating-point coercion.
use App\Domain\Identity\Registration;
use App\Domain\Migration\BillingNewBatchPlanner;
use App\Http\Controllers\LegacyImportController;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Ramsey\Uuid\Uuid;

[$script, $phase, $application, $directory] = $argv + [null, null, null, null];
require $application.'/vendor/autoload.php';
$app = require $application.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
umask(0077);

function ensure(bool $condition, string $code): void
{
    if (! $condition) {
        throw new RuntimeException($code);
    }
}

function loadPrivate(string $name): array
{
    global $directory;

    return json_decode(file_get_contents($directory.'/'.$name), true, 512, JSON_THROW_ON_ERROR);
}

function savePrivate(string $name, array $value): void
{
    global $directory;
    $handle = fopen($directory.'/'.$name, 'xb');
    ensure($handle !== false, 'private_output_already_exists');
    try {
        $bytes = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
        ensure(fwrite($handle, $bytes) === strlen($bytes) && fflush($handle), 'private_output_incomplete');
    } finally {
        fclose($handle);
    }
}

function callImport(User $owner, string $method, int $organization, array $payload = [], ?string $batch = null): array
{
    $request = Request::create('/rehearsal/'.$method, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    app()->instance('request', $request);
    // Rebinding Laravel's request resets the auth resolver; set the explicitly
    // owned rehearsal actor after rebinding, without creating any login session.
    $request->setUserResolver(fn () => $owner);
    $controller = new LegacyImportController;
    $response = $batch === null ? $controller->{$method}($request, $organization) : $controller->{$method}($request, $organization, $batch);

    return [$response->getStatusCode(), $response->getData(true)['data']];
}

function normalizedExpression(string $expression, string $table): array
{
    ensure(preg_match('/^[a-z_][a-z0-9_]*$/D', $table) === 1, 'unexpected_expression_table');
    $plan = DB::selectOne('EXPLAIN (VERBOSE, COSTS OFF, FORMAT JSON) SELECT ('.$expression.') AS invariant FROM "'.$table.'" LIMIT 0');
    $parsed = json_decode($plan->{'QUERY PLAN'}, true, 512, JSON_THROW_ON_ERROR);

    return $parsed[0]['Plan']['Output'];
}

function inspectDatabase(): array
{
    $counts = [];
    $digests = [];
    foreach (DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema='public' AND table_type='BASE TABLE' ORDER BY table_name") as $table) {
        ensure((bool) preg_match('/^[a-z_][a-z0-9_]*$/D', $table->table_name), 'unexpected_table_name');
        $rows = DB::table($table->table_name)->get()->map(function ($row) {
            $row = (array) $row;
            ksort($row);

            return json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        })->all();
        sort($rows, SORT_STRING);
        $counts[$table->table_name] = count($rows);
        $digests[$table->table_name] = hash('sha256', implode("\n", $rows));
    }
    $columns = DB::select("SELECT table_name,column_name,ordinal_position,column_default,is_nullable,data_type,udt_name FROM information_schema.columns WHERE table_schema='public' ORDER BY table_name,ordinal_position");
    $constraints = DB::select("SELECT c.relname,p.conname,p.contype,p.convalidated,p.condeferrable,p.condeferred,p.connoinherit,pg_get_constraintdef(p.oid) AS definition,pg_get_expr(p.conbin,p.conrelid) AS expression FROM pg_constraint p JOIN pg_class c ON c.oid=p.conrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' ORDER BY c.relname,p.conname");
    foreach ($constraints as $constraint) {
        if ($constraint->contype === 'c') {
            // pg_dump/reparse can move array casts and flatten parentheses without
            // changing a CHECK. Compare PostgreSQL's normalized expression, while
            // retaining validation/deferrability metadata. EXPLAIN never runs rows.
            $constraint->definition = normalizedExpression($constraint->expression, $constraint->relname);
        }
        unset($constraint->expression);
    }
    $sequences = DB::select("SELECT sequencename,start_value,min_value,max_value,increment_by,cycle,cache_size,last_value FROM pg_sequences WHERE schemaname='public' ORDER BY sequencename");
    $indexes = DB::select("SELECT t.relname AS tablename,c.relname AS indexname,pg_get_indexdef(i.indexrelid) AS indexdef,pg_get_expr(i.indpred,i.indrelid) AS predicate,i.indisunique,i.indisprimary,i.indnullsnotdistinct,i.indisvalid,i.indisready,i.indimmediate FROM pg_index i JOIN pg_class t ON t.oid=i.indrelid JOIN pg_class c ON c.oid=i.indexrelid JOIN pg_namespace n ON n.oid=t.relnamespace WHERE n.nspname='public' ORDER BY t.relname,c.relname");
    foreach ($indexes as $index) {
        if ($index->predicate !== null) {
            // Partial-index predicates undergo the same harmless dump/reparse
            // cast rewrites as CHECKs. Compare their normalized expressions,
            // retaining the entire index definition before its predicate and
            // all uniqueness/readiness/validity flags.
            $suffix = ' WHERE '.$index->predicate;
            ensure(str_ends_with($index->indexdef, $suffix), 'unexpected_partial_index_definition');
            $index->indexdef = substr($index->indexdef, 0, -strlen($suffix));
            $index->predicate = normalizedExpression($index->predicate, $index->tablename);
        }
    }
    $triggers = DB::select("SELECT c.relname,t.tgname,pg_get_triggerdef(t.oid) AS definition FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND NOT t.tgisinternal ORDER BY c.relname,t.tgname");
    $ownership = DB::select("SELECT c.relname,c.relkind,pg_get_userbyid(c.relowner) AS owner,c.relacl::text AS grants FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND c.relkind IN ('r','p','S','v','m','f') ORDER BY c.relname");

    return ['counts' => $counts, 'data_sha256' => hash('sha256', json_encode($digests, JSON_THROW_ON_ERROR)),
        'schema_sha256' => hash('sha256', json_encode([$columns, $constraints, $indexes, $triggers, $ownership], JSON_THROW_ON_ERROR)),
        'sequences_sha256' => hash('sha256', json_encode($sequences, JSON_THROW_ON_ERROR))];
}

try {
    ensure(app()->environment('testing') && DB::connection()->getDriverName() === 'pgsql', 'testing_postgres_required');
    $control = loadPrivate('rehearsal-control.json');
    ensure(count($control['databases'] ?? []) === 3 && count(array_unique($control['databases'])) === 3, 'dedicated_database_control_required');
    foreach ($control['databases'] as $name) {
        ensure(preg_match('/^madn_legacy_[a-z][a-z0-9_]{0,20}_(rehearsal|restored|rollback)$/D', $name) === 1, 'dedicated_database_name_required');
    }
    ensure(in_array(DB::connection()->getDatabaseName(), $control['databases'], true), 'dedicated_database_required');
    ensure(str_starts_with((string) config('database.connections.pgsql.host'), '/'), 'unix_socket_required');
    ensure(DB::selectOne('SELECT inet_server_addr() IS NULL AS local')->local === true, 'socket_connection_required');
    ensure(is_dir($directory) && ! is_link($directory) && (fileperms($directory) & 0077) === 0, 'private_directory_required');
    ensure(! str_starts_with(realpath($directory).'/', realpath($application).'/'), 'private_directory_must_be_outside_checkout');
    foreach (['network.enabled', 'network.discovery_enabled', 'billing.scheduler_enabled', 'tripay.enabled', 'noc.enabled', 'cpe.enabled'] as $key) {
        ensure(! config($key), 'external_features_must_be_disabled');
    }
    Http::preventStrayRequests();
    if ($phase === 'inspect') {
        $report = inspectDatabase();
    } elseif ($phase === 'prepare') {
        ensure(DB::table('organizations')->count() === 0 && DB::table('users')->count() === 0, 'prepare_requires_empty_application_database');
        $source = loadPrivate('decimal-input.json');
        $control = loadPrivate('rehearsal-control.json');
        ensure($source['format'] === 'billingnew-readonly-source-v1', 'unsupported_source_format');
        $counts = ['source_customers' => count($source['customers']), 'deleted' => 0, 'unsupported_static' => 0, 'pppoe' => 0, 'ipoe' => 0,
            'phone_normalized' => 0, 'phone_quarantined' => 0, 'email_quarantined' => 0, 'paid_invoices_excluded' => 0];
        $quarantine = [];
        $customers = [];
        $packageRows = [];
        foreach ($source['packages'] as $row) {
            ensure(! isset($packageRows[$row['id']]), 'duplicate_package_id');
            ensure(is_string($row['harga']) && preg_match('/^[0-9]+(?:\.0{1,2})?$/D', $row['harga']) && (int) $row['harga'] <= 1000000000000, 'noninteger_or_unbounded_catalog_price');
            $packageRows[$row['id']] = $row;
        }
        $ids = [];
        foreach ($source['customers'] as $row) {
            ensure(! isset($ids[$row['id']]), 'duplicate_customer_id');
            $ids[$row['id']] = true;
            if ($row['deleted_at'] !== null) {
                $counts['deleted']++;
                $quarantine[] = ['source_id' => $row['id'], 'reason' => 'deleted_source_record', 'disposition' => 'excluded'];

                continue;
            }
            if ($row['access_type'] === 'static') {
                $counts['unsupported_static']++;
                $quarantine[] = ['source_id' => $row['id'], 'reason' => 'unsupported_static_access', 'disposition' => 'excluded'];

                continue;
            }
            ensure(in_array($row['access_type'], ['pppoe', 'ipoe'], true) && isset($packageRows[$row['paket_id']]), 'unknown_access_or_package');
            $counts[$row['access_type']]++;
            $phone = $row['nomor_hpwa'] === null || trim($row['nomor_hpwa']) === '' ? null : Registration::normalizePhone($row['nomor_hpwa']);
            if ($phone !== null && ! preg_match('/^\+[1-9][0-9]{7,14}$/D', $phone)) {
                $quarantine[] = ['source_id' => $row['id'], 'field' => 'nomor_hpwa', 'reason' => 'invalid_phone', 'disposition' => 'null_in_rehearsal_only'];
                $phone = null;
                $counts['phone_quarantined']++;
            } elseif ($phone !== $row['nomor_hpwa']) {
                $counts['phone_normalized']++;
            }
            $email = $row['email'] === null || trim($row['email']) === '' ? null : strtolower(trim($row['email']));
            if ($email !== null && Validator::make(['email' => $email], ['email' => ['email:rfc', 'max:128']])->fails()) {
                $quarantine[] = ['source_id' => $row['id'], 'field' => 'email', 'reason' => 'invalid_email', 'disposition' => 'null_in_rehearsal_only'];
                $email = null;
                $counts['email_quarantined']++;
            }
            $customers[] = [...$row, 'nomor_hpwa' => $phone, 'email' => $email, 'segment' => 'residential',
                'site_label' => 'REHEARSAL ONLY — unverified site', 'site_address' => 'UNVERIFIED: source has no approved site address; block production adoption'];
            $quarantine[] = ['source_id' => $row['id'], 'fields' => ['segment', 'site_label', 'site_address', 'account_grouping'],
                'reason' => 'source_fields_unverified', 'disposition' => 'explicit_rehearsal_placeholders_only'];
        }
        ensure($counts['source_customers'] === $source['controls']['customers'] && count($customers) === $source['controls']['supported']
            && $source['controls']['not_deleted'] === $counts['source_customers'] - $counts['deleted']
            && $counts['unsupported_static'] === $source['controls']['unsupported_static'], 'independent_customer_controls_mismatch');
        ensure((int) $source['controls']['pending_gateway'] === 0, 'unresolved_gateway_requires_reconciliation');
        $approvedIds = array_fill_keys(array_column($customers, 'id'), true);
        $invoices = [];
        $opening = 0;
        foreach ($source['invoices'] as $invoice) {
            if ($invoice['status'] === 'paid') {
                $counts['paid_invoices_excluded']++;

                continue;
            }
            ensure($invoice['status'] === 'pending' && isset($approvedIds[$invoice['customer_id']]) && (int) $invoice['active_paid_count'] === 0, 'unreconciled_opening_invoice');
            ensure(is_string($invoice['amount']) && preg_match('/^[1-9][0-9]*(?:\.0{1,2})?$/D', $invoice['amount']), 'noninteger_opening_amount');
            $opening += (int) $invoice['amount'];
            $invoices[] = $invoice;
        }
        ensure(count($invoices) === $source['controls']['pending_invoices'] && (string) $opening === explode('.', (string) $source['controls']['opening_idr'])[0], 'independent_opening_controls_mismatch');
        $organization = DB::table('organizations')->insertGetId(['name' => 'REHEARSAL ONLY — unverified BILLINGNEW mapping', 'slug' => 'billingnew-rehearsal']);
        $owner = User::create(['name' => 'Rehearsal synthetic operator', 'phone' => '+6286200000991', 'password' => Hash::make(bin2hex(random_bytes(24)))]);
        $owner->forceFill(['phone_verified_at' => now()])->save();
        DB::table('organization_memberships')->insert(['organization_id' => $organization, 'user_id' => $owner->id, 'is_owner' => true]);
        // Exercise the canonical readiness endpoint on the unchanged source
        // fields before introducing the explicitly quarantined lab placeholders.
        $readinessSnapshot = ['format' => 'billingnew-v1', 'source' => 'billingnew-rehearsal-'.substr($control['raw_snapshot_sha256'], 0, 12),
            'request_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'madn-rehearsal-review:'.$control['raw_snapshot_sha256'])->toString(),
            'cutoff_on' => $control['cutoff_on'], 'expected_totals' => ['customers' => $source['controls']['customers'],
                'locations' => $source['controls']['customers'], 'services' => $source['controls']['customers'],
                'open_items' => $source['controls']['pending_invoices'], 'opening_idr' => $opening],
            'product_map' => [], 'customers' => $source['customers'],
            'invoices' => array_values(array_filter($source['invoices'], fn ($row) => $row['status'] === 'pending'))];
        [$readinessStatus, $readiness] = callImport($owner, 'reviewBillingNew', $organization, $readinessSnapshot);
        ensure($readinessStatus === 200 && $readiness['independent_totals_match'] && ! $readiness['ready_for_planning'], 'source_readiness_must_preserve_missing_fields');
        savePrivate('original-source-readiness.json', $readiness);
        $maps = [];
        foreach ($customers as $row) {
            $key = $row['paket_id'].':'.$row['access_type'];
            if (isset($maps[$key])) {
                continue;
            }
            $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'madn-rehearsal:'.$control['raw_snapshot_sha256'].':'.$key)->toString();
            DB::table('products')->insert(['id' => $id, 'organization_id' => $organization, 'code' => 'rehearsal-'.$row['paket_id'].'-'.$row['access_type'], 'current_revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('product_revisions')->insert(['organization_id' => $organization, 'product_id' => $id, 'revision' => 1,
                'name' => 'REHEARSAL ONLY — unverified tariff '.$row['paket_id'].' '.$row['access_type'],
                'billing_mode' => 'prepaid', 'access_type' => $row['access_type'], 'monthly_price_idr' => (int) $packageRows[$row['paket_id']]['harga'],
                'download_kbps' => 1, 'upload_kbps' => 1, 'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => false, 'created_at' => now()]);
            $maps[$key] = ['paket_id' => $row['paket_id'], 'access_type' => $row['access_type'], 'product_id' => $id, 'product_revision' => 1];
            $quarantine[] = ['package_key' => $key, 'fields' => ['billing_mode', 'download_kbps', 'upload_kbps', 'installation_fee_idr', 'installation_timing'],
                'reason' => 'commercial_policy_unverified', 'disposition' => 'unavailable_rehearsal_catalog_only'];
        }
        $snapshot = ['format' => 'billingnew-v1', 'source' => 'billingnew-rehearsal-'.substr($control['raw_snapshot_sha256'], 0, 12),
            'request_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'madn-rehearsal-plan:'.$control['raw_snapshot_sha256'])->toString(),
            'cutoff_on' => $control['cutoff_on'], 'expected_totals' => ['customers' => count($customers), 'locations' => count($customers), 'services' => count($customers), 'open_items' => count($invoices), 'opening_idr' => $opening],
            'product_map' => array_values($maps), 'customers' => $customers, 'invoices' => $invoices];
        savePrivate('normalized-rehearsal-only.json', $snapshot);
        savePrivate('quarantine-review.json', ['production_ready' => false, 'records' => $quarantine]);
        [$normalizedStatus, $normalizedReadiness] = callImport($owner, 'reviewBillingNew', $organization, $snapshot);
        ensure($normalizedStatus === 200 && $normalizedReadiness['ready_for_planning'], 'rehearsal_fields_must_satisfy_adapter_validation');
        savePrivate('normalized-rehearsal-readiness.json', ['source_fields_verified' => false, 'production_ready' => false, 'report' => $normalizedReadiness]);
        $plan = (new BillingNewBatchPlanner)->plan($snapshot);
        foreach ($plan['batches'] as $batch) {
            $handle = fopen($directory.'/'.$batch['file'], 'xb');
            ensure($handle !== false && fwrite($handle, $batch['bytes']) === strlen($batch['bytes']), 'batch_write_failed');
            fclose($handle);
        }
        savePrivate('batch-manifest.json', $plan['manifest']);
        savePrivate('actor.json', ['organization_id' => $organization, 'owner_id' => $owner->id]);
        $report = ['phase' => 'prepared', 'source_sha256' => $control['raw_snapshot_sha256'], 'source_counts' => $counts,
            'normalized_totals' => $snapshot['expected_totals'], 'catalog_mappings' => count($maps), 'batch_sizes' => array_column(array_column($plan['manifest']['batches'], 'expected_totals'), 'services'),
            'original_source_readiness' => ['status' => $readiness['status'], 'blocked_services' => $readiness['blocked_services'], 'blocker_counts' => $readiness['blocker_counts']],
            'production_ready' => false, 'customer_field_review_count' => count($customers), 'catalog_policy_review_count' => count($maps)];
    } elseif (in_array($phase, ['import', 'replay'], true)) {
        $actor = loadPrivate('actor.json');
        $owner = User::findOrFail($actor['owner_id']);
        $organization = $actor['organization_id'];
        ensure(DB::table('organizations')->where('id', $organization)->value('slug') === 'billingnew-rehearsal', 'owned_organization_required');
        if ($phase === 'import') {
            ensure(DB::table('customer_accounts')->count() === 0, 'import_requires_prepared_unpopulated_database');
        }
        $manifest = loadPrivate('batch-manifest.json');
        $batches = [];
        $blockers = [];
        foreach ($manifest['batches'] as $entry) {
            ensure(preg_match('/^batch-[0-9]{3}\.json$/D', $entry['file']) === 1, 'invalid_manifest_filename');
            ensure(hash_file('sha256', $directory.'/'.$entry['file']) === $entry['sha256'] && filesize($directory.'/'.$entry['file']) === $entry['bytes'], 'batch_manifest_mismatch');
            $payload = loadPrivate($entry['file']);
            [$status, $stage] = callImport($owner, 'stageBillingNew', $organization, $payload);
            ensure($status === ($phase === 'import' ? 201 : 200) && $stage['conflicts'] === [] && $stage['totals'] == $entry['expected_totals'], 'stage_conflict_or_totals');
            [$replayStatus, $replay] = callImport($owner, 'stageBillingNew', $organization, $payload);
            ensure($replayStatus === 200 && $replay['id'] === $stage['id'] && $replay['digest'] === $stage['digest'], 'stage_replay_failed');
            $commit = ['expected_digest' => $stage['digest'], 'note' => 'Isolated rehearsal only; all source and catalog placeholders remain quarantined. No production adoption approved.', 'confirmed' => true];
            [$committedStatus] = callImport($owner, 'commit', $organization, $commit, $stage['id']);
            $beforeReplay = inspectDatabase();
            [$committedReplayStatus] = callImport($owner, 'commit', $organization, $commit, $stage['id']);
            ensure($committedStatus === 200 && $committedReplayStatus === 200 && inspectDatabase() === $beforeReplay, 'commit_replay_changed_data');
            [, $reconciled] = callImport($owner, 'reconciliation', $organization, [], $stage['id']);
            ensure($reconciled['integrity_ok'] && $reconciled['conflicts'] === [], 'reconciliation_integrity_failed');
            foreach ($reconciled['services'] as $service) {
                foreach ($service['blockers'] as $blocker) {
                    $blockers[$blocker] = ($blockers[$blocker] ?? 0) + 1;
                }
            }
            $batches[] = ['file_sha256' => $entry['sha256'], 'stage_digest' => $stage['digest'], 'totals' => $stage['totals'], 'stage_replay_unchanged' => true, 'commit_replay_unchanged' => true, 'integrity_ok' => true];
        }
        $totals = $manifest['source_totals'];
        foreach (['customers' => 'customer_accounts', 'locations' => 'service_locations', 'services' => 'subscriptions', 'open_items' => 'invoices'] as $field => $table) {
            ensure(DB::table($table)->count() === $totals[$field], 'import_count_mismatch');
        }
        ensure((int) DB::table('invoices')->sum('amount_idr') === $totals['opening_idr'], 'opening_amount_mismatch');
        ensure(DB::table('subscriptions')->where('status', 'legacy_unbound')->whereNull('activated_at')->count() === $totals['services'], 'unexpected_activation');
        foreach (['billing_accounts', 'network_intents', 'provisioning_outbox', 'installation_orders', 'payments', 'tripay_checkouts', 'customer_portal_bindings'] as $table) {
            ensure(DB::table($table)->count() === 0, 'unexpected_side_effect');
        }
        $report = ['phase' => $phase === 'import' ? 'imported' : 'replayed', 'batches' => $batches, 'counts' => $totals,
            'source_keys' => DB::table('legacy_import_keys')->count(), 'legacy_unbound' => $totals['services'],
            'side_effect_rows' => 0, 'cutover_blocker_counts' => $blockers, 'production_ready' => false];
    } else {
        throw new RuntimeException('invalid_phase');
    }
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    exit(0);
} catch (Throwable $error) {
    // SQL/validation exceptions may embed customer fields. Retain details only privately.
    if (is_dir($directory) && (fileperms($directory) & 0077) === 0) {
        file_put_contents($directory.'/failure-'.$phase.'-'.getmypid().'.log', get_class($error)."\n".$error->getMessage()."\n".$error->getTraceAsString()."\n", LOCK_EX);
    }
    fwrite(STDERR, 'Rehearsal phase failed; inspect its private failure log. No customer values emitted.'."\n");
    exit(1);
}
