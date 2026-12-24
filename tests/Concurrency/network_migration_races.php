<?php

use App\Http\Controllers\LegacyImportController;
use App\Http\Controllers\NetworkPlanController;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Isolated QA only:
 * APP_ENV=testing DB_CONNECTION=pgsql DB_DATABASE=madn_test php tests/Concurrency/network_migration_races.php
 *
 * Real controllers, scope checks, independent PostgreSQL connections and
 * observed lock contention. HTTP middleware has separate feature coverage.
 * No remote reads, device writes, payments, or actual customer migration.
 */
final class NetworkMigrationRaceHarness
{
    private const READY_SECONDS = 10;

    private const CASE_SECONDS = 30;

    private array $organizations = [];

    private array $users = [];

    private array $processes = [];

    private string $directory;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir().'/madn-network-races-'.getmypid().'-'.bin2hex(random_bytes(6));
        if (! mkdir($this->directory, 0700)) {
            throw new RuntimeException('Could not create private network race directory.');
        }
    }

    public function run(): array
    {
        $cases = [];
        foreach (['same_fixed_ip', 'overlapping_ipv4_pools', 'competing_import_batches', 'same_import_replay'] as $name) {
            try {
                $fixture = $this->fixture($name, in_array($name, ['same_fixed_ip', 'overlapping_ipv4_pools'], true));
                $result = match ($name) {
                    'same_fixed_ip' => $this->fixedIpCase($fixture),
                    'overlapping_ipv4_pools' => $this->poolCase($fixture),
                    default => $this->importCase($fixture, $name === 'same_import_replay'),
                };
                $cases[$name] = ['ok' => ! in_array(false, $result['checks'], true), ...$result];
            } catch (Throwable $e) {
                $cases[$name] = ['ok' => false, 'error' => ['class' => get_class($e), 'message' => $e->getMessage()]];
            }
        }
        $passed = count(array_filter($cases, fn (array $case): bool => $case['ok']));

        return ['ok' => $passed === 4, 'scope' => 'synthetic_network_migration_postgresql_concurrency',
            'cases_total' => count($cases), 'cases_passed' => $passed, 'cases_failed' => count($cases) - $passed,
            'cases_skipped' => 0, 'cases' => $cases];
    }

    private function fixture(string $name, bool $network): array
    {
        return DB::transaction(function () use ($name, $network): array {
            $stamp = now();
            $org = DB::table('organizations')->insertGetId(['name' => 'Synthetic network race',
                'slug' => 'network-race-'.Str::uuid(), 'created_at' => $stamp, 'updated_at' => $stamp]);
            $this->organizations[] = $org;
            $user = (string) Str::uuid();
            $this->users[] = $user;
            DB::table('users')->insert(['id' => $user, 'name' => 'Synthetic network race owner',
                'phone' => '+628'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
                'phone_verified_at' => $stamp, 'password' => Hash::make('synthetic-race-password-only'),
                'created_at' => $stamp, 'updated_at' => $stamp]);
            DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $user,
                'is_owner' => true, 'created_at' => $stamp, 'updated_at' => $stamp]);
            $product = (string) Str::uuid();
            DB::table('products')->insert(['id' => $product, 'organization_id' => $org,
                'code' => 'race-'.substr($product, 0, 8), 'current_revision' => 1, 'created_at' => $stamp, 'updated_at' => $stamp]);
            DB::table('product_revisions')->insert(['organization_id' => $org, 'product_id' => $product,
                'revision' => 1, 'name' => 'Synthetic race plan', 'billing_mode' => 'prepaid', 'access_type' => 'pppoe',
                'monthly_price_idr' => 150000, 'download_kbps' => 10000, 'upload_kbps' => 5000,
                'installation_fee_idr' => 0, 'installation_timing' => 'free', 'available' => true, 'created_at' => $stamp]);
            $fixture = ['name' => $name, 'organization' => $org, 'user' => $user, 'product' => $product];
            if (! $network) {
                return $fixture;
            }
            $create = fn (string $resource, array $input): string => (new NetworkPlanController)
                ->create($this->request($fixture, $input), $org, $resource)->getData(true)['data']['id'];
            $domain = $create('domains', ['name' => 'Synthetic race domain']);
            $nas = $create('nas', ['name' => 'Synthetic race NAS', 'domain_id' => $domain, 'auth_authority' => 'local']);
            $pool = $create('pools', ['name' => 'Synthetic race pool', 'domain_id' => $domain, 'network' => '192.0.2.0/24']);
            $mapping = $create('mappings', ['nas_id' => $nas, 'product_id' => $product, 'product_revision' => 1,
                'local_profile' => 'qa-race-normal', 'radius_group' => 'qa-race-normal']);
            $customer = (string) Str::uuid();
            $location = (string) Str::uuid();
            DB::table('customer_accounts')->insert(['id' => $customer, 'organization_id' => $org,
                'name' => 'Synthetic network customer', 'segment' => 'residential', 'version' => 1,
                'created_at' => $stamp, 'updated_at' => $stamp]);
            DB::table('service_locations')->insert(['id' => $location, 'organization_id' => $org, 'customer_id' => $customer,
                'label' => 'Synthetic site', 'address' => 'Synthetic address', 'version' => 1, 'created_at' => $stamp, 'updated_at' => $stamp]);
            $subscriptions = [];
            for ($index = 0; $index < 2; $index++) {
                $subscription = (string) Str::uuid();
                $subscriptions[] = $subscription;
                DB::table('subscriptions')->insert(['id' => $subscription, 'organization_id' => $org,
                    'customer_id' => $customer, 'location_id' => $location, 'product_id' => $product, 'product_revision' => 1,
                    'request_id' => (string) Str::uuid(), 'status' => 'pending_installation', 'created_at' => $stamp, 'updated_at' => $stamp]);
                DB::table('installation_orders')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org,
                    'subscription_id' => $subscription, 'installation_fee_idr' => 0, 'installation_timing' => 'free',
                    'status' => 'ready_for_provisioning', 'version' => 2, 'created_by' => $user, 'approved_by' => $user,
                    'approved_at' => $stamp, 'created_at' => $stamp, 'updated_at' => $stamp]);
            }

            return [...$fixture, 'domain' => $domain, 'nas' => $nas, 'pool' => $pool, 'mapping' => $mapping, 'subscriptions' => $subscriptions];
        });
    }

    private function request(array $fixture, array $input): Request
    {
        $request = Request::create('/api/v1/organizations/'.$fixture['organization'].'/synthetic-race', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode($input, JSON_THROW_ON_ERROR));
        $user = User::query()->findOrFail($fixture['user']);
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function fixedIpCase(array $fixture): array
    {
        $actions = [];
        foreach ($fixture['subscriptions'] as $index => $subscription) {
            $input = ['nas_id' => $fixture['nas'], 'pool_id' => $fixture['pool'], 'mapping_id' => $fixture['mapping'],
                'ip_address' => '192.0.2.20', 'pppoe_username' => 'qa-fixed-race-'.$index];
            $actions[] = fn () => (new NetworkPlanController)->prepare($this->request($fixture, $input), $fixture['organization'], $subscription);
        }
        $race = $this->race($fixture, $actions);
        $org = $fixture['organization'];
        $intents = DB::table('network_intents')->where('organization_id', $org)->get();
        $jobs = DB::table('provisioning_outbox')->where('organization_id', $org)->get();
        $statuses = array_column($race['workers'], 'response_status');
        sort($statuses);
        $checks = [
            'both_workers_contended' => $this->healthy($race),
            'one_created_one_conflict' => $statuses === [201, 409],
            'one_fixed_ip_reserved' => $intents->count() === 1 && $intents[0]->ip_address === '192.0.2.20'
                && $intents[0]->desired_state === 'disabled' && $intents[0]->applied_version === 0,
            'exact_two_blocked_targets' => $jobs->count() === 2 && $jobs->pluck('target')->sort()->values()->all() === ['mikrotik_local', 'radius']
                && $jobs->every(fn ($job): bool => $job->intent_id === $intents->first()?->id && $job->status === 'blocked'),
            'one_preparation_audit' => $this->auditCount($org, 'network.intent_prepared') === 1,
            'no_activation_or_credential' => DB::table('subscriptions')->where('organization_id', $org)->where('status', 'pending_installation')->count() === 2
                && DB::table('network_credentials')->where('organization_id', $org)->count() === 0,
            'no_financial_change' => $this->emptyLedger($org),
            'no_remote_request' => array_sum(array_column($race['workers'], 'http_requests_attempted')) === 0,
        ];

        return ['race' => $race, 'checks' => $checks, 'reservations' => $intents->count(), 'outbox_rows' => $jobs->count()];
    }

    private function poolCase(array $fixture): array
    {
        $actions = [];
        foreach (['198.51.100.0/24', '198.51.100.0/25'] as $index => $network) {
            $input = ['name' => 'Synthetic competing pool '.$index, 'domain_id' => $fixture['domain'], 'network' => $network];
            $actions[] = fn () => (new NetworkPlanController)->create($this->request($fixture, $input), $fixture['organization'], 'pools');
        }
        $race = $this->race($fixture, $actions);
        $org = $fixture['organization'];
        $pools = DB::table('ip_pools')->where('organization_id', $org)->where('id', '<>', $fixture['pool'])->get();
        $statuses = array_column($race['workers'], 'response_status');
        sort($statuses);
        $checks = [
            'both_workers_contended' => $this->healthy($race),
            'one_created_one_conflict' => $statuses === [201, 409],
            'one_overlapping_pool' => $pools->count() === 1 && in_array($pools[0]->network, ['198.51.100.0/24', '198.51.100.0/25'], true),
            'original_pool_unchanged' => DB::table('ip_pools')->where('id', $fixture['pool'])->value('network') === '192.0.2.0/24',
            'one_new_pool_audit' => $this->auditCount($org, 'network.pools.created') === 2,
            'no_reservation_or_outbox' => DB::table('network_intents')->where('organization_id', $org)->count() === 0
                && DB::table('provisioning_outbox')->where('organization_id', $org)->count() === 0,
            'no_financial_change' => $this->emptyLedger($org),
            'no_remote_request' => array_sum(array_column($race['workers'], 'http_requests_attempted')) === 0,
        ];

        return ['race' => $race, 'checks' => $checks, 'new_pools' => $pools->count()];
    }

    private function importCase(array $fixture, bool $same): array
    {
        $today = now('Asia/Jakarta')->toDateString();
        $input = ['request_id' => (string) Str::uuid(), 'source' => 'synthetic-network-race', 'cutoff_on' => $today,
            'expected_totals' => ['customers' => 1, 'locations' => 1, 'services' => 1, 'open_items' => 1, 'opening_idr' => 100000],
            'customers' => [['legacy_id' => 'synthetic-customer', 'name' => 'Synthetic imported account',
                'segment' => 'residential', 'phone' => null, 'email' => null,
                'locations' => [['legacy_id' => 'synthetic-location', 'label' => 'Synthetic site', 'address' => 'Synthetic address',
                    'services' => [['legacy_id' => 'synthetic-service', 'product_id' => $fixture['product'], 'product_revision' => 1,
                        'open_items' => [['legacy_id' => 'synthetic-invoice', 'issued_on' => $today, 'due_on' => $today, 'outstanding_idr' => 100000]],
                    ]],
                ]],
            ]]];
        $controller = new LegacyImportController;
        $first = $controller->stage($this->request($fixture, $input), $fixture['organization'])->getData(true)['data'];
        $second = $same ? $first : $controller->stage(
            $this->request($fixture, [...$input, 'request_id' => (string) Str::uuid()]), $fixture['organization'],
        )->getData(true)['data'];
        if ($first['conflicts'] !== [] || $second['conflicts'] !== []) {
            throw new RuntimeException('Synthetic staged imports must both start without conflicts.');
        }
        $actions = [];
        foreach ([$first, $second] as $batch) {
            $confirmation = ['expected_digest' => $batch['digest'], 'note' => 'Synthetic control totals verified', 'confirmed' => true];
            $actions[] = fn () => (new LegacyImportController)->commit(
                $this->request($fixture, $confirmation), $fixture['organization'], $batch['id'],
            );
        }
        $race = $this->race($fixture, $actions);
        $org = $fixture['organization'];
        $statuses = array_column($race['workers'], 'response_status');
        sort($statuses);
        $keys = DB::table('legacy_import_keys')->where('organization_id', $org)->get();
        $invoices = DB::table('invoices')->where('organization_id', $org)->get();
        $checks = [
            'both_workers_contended' => $this->healthy($race),
            'expected_commit_responses' => $statuses === ($same ? [200, 200] : [200, 409]),
            'one_committed_batch' => DB::table('legacy_imports')->where('organization_id', $org)->whereNotNull('committed_at')->count() === 1,
            'exact_source_mapping' => $keys->count() === 4 && $keys->pluck('kind')->sort()->values()->all() === ['customer', 'invoice', 'location', 'subscription']
                && $keys->pluck('import_id')->unique()->count() === 1,
            'one_unbound_service' => DB::table('customer_accounts')->where('organization_id', $org)->count() === 1
                && DB::table('service_locations')->where('organization_id', $org)->count() === 1
                && DB::table('subscriptions')->where('organization_id', $org)->count() === 1
                && DB::table('subscriptions')->where('organization_id', $org)->where('status', 'legacy_unbound')
                    ->whereNull('activated_at')->whereNull('activation_intent_id')->count() === 1,
            'opening_ledger_exact_once' => $invoices->count() === 1 && (int) $invoices->sum('amount_idr') === 100000
                && $invoices[0]->kind === 'legacy_opening' && $invoices[0]->paid_at === null,
            'one_commit_audit' => $this->auditCount($org, 'legacy.import_committed') === 1,
            'no_payment_or_adoption' => DB::table('payments')->where('organization_id', $org)->count() === 0
                && DB::table('payment_allocations')->where('organization_id', $org)->count() === 0
                && DB::table('network_intents')->where('organization_id', $org)->count() === 0
                && DB::table('provisioning_outbox')->where('organization_id', $org)->count() === 0
                && DB::table('observed_network_bindings')->where('organization_id', $org)->count() === 0,
            'no_remote_request' => array_sum(array_column($race['workers'], 'http_requests_attempted')) === 0,
        ];
        if ($same) {
            $checks['replay_returns_original_batch'] = array_unique(array_column($race['workers'], 'record_id')) === [$first['id']];
        } else {
            $checks['loser_remains_uncommitted'] = DB::table('legacy_imports')->where('organization_id', $org)->whereNull('committed_at')->count() === 1;
        }

        return ['race' => $race, 'checks' => $checks, 'mapped_entities' => $keys->count(), 'opening_idr' => (int) $invoices->sum('amount_idr')];
    }

    private function auditCount(int $org, string $event): int
    {
        return DB::table('audit_events')->where('organization_id', $org)->where('event', $event)->count();
    }

    private function emptyLedger(int $org): bool
    {
        return DB::table('invoices')->where('organization_id', $org)->count() === 0
            && DB::table('payments')->where('organization_id', $org)->count() === 0
            && DB::table('payment_allocations')->where('organization_id', $org)->count() === 0;
    }

    private function healthy(array $race): bool
    {
        return $race['observed_waiting_workers'] === 2 && count($race['workers']) === 2
            && count(array_unique(array_column($race['workers'], 'pg_backend_pid'))) === 2
            && array_all($race['workers'], fn (array $worker): bool => $worker['ok'] && $worker['exit_code'] === 0);
    }

    private function race(array $fixture, array $actions): array
    {
        $prefix = $this->directory.'/'.$fixture['name'];
        $started = $this->clock();
        $deadline = $started + self::CASE_SECONDS;
        $pids = $statuses = [];
        // No live PDO connection is inherited by a child.
        DB::purge('pgsql');
        try {
            foreach ($actions as $index => $action) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Could not fork network race worker.');
                }
                if ($pid === 0) {
                    $this->worker($index, $prefix, $action);
                }
                $pids[$index] = $pid;
                $this->processes[$pid] = true;
            }
            $readyDeadline = min($deadline, $this->clock() + self::READY_SECONDS);
            while (! is_file($prefix.'-ready-0.json') || ! is_file($prefix.'-ready-1.json')) {
                $this->reap($pids, $statuses);
                $this->requireRunning($statuses, $prefix);
                if ($this->clock() >= $readyDeadline) {
                    throw new RuntimeException('Network worker readiness deadline exceeded.');
                }
                usleep(10000);
            }
            $ready = [$this->read($prefix.'-ready-0.json'), $this->read($prefix.'-ready-1.json')];
            $backends = array_column($ready, 'pg_backend_pid');
            if (count(array_unique($backends)) !== 2 || min($backends) <= 0) {
                throw new RuntimeException('Workers did not obtain independent PostgreSQL backends.');
            }
            DB::statement("SET statement_timeout = '10s'");
            DB::statement("SET lock_timeout = '8s'");
            DB::beginTransaction();
            $coordinator = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            if (in_array($coordinator, $backends, true)) {
                throw new RuntimeException('A worker inherited the coordinator backend.');
            }
            DB::table('organizations')->where('id', $fixture['organization'])->lockForUpdate()->first();
            $this->write($prefix.'-start.json', ['start' => true]);
            $contentionDeadline = min($deadline, $this->clock() + 5);
            do {
                $this->reap($pids, $statuses);
                $this->requireRunning($statuses, $prefix);
                $waiting = DB::select('SELECT pid,cardinality(pg_blocking_pids(pid)) AS blockers FROM unnest(ARRAY[?,?]::integer[]) AS workers(pid)', $backends);
                $blocked = count(array_filter($waiting, fn ($row): bool => (int) $row->blockers > 0));
                if ($blocked === 2) {
                    break;
                }
                if ($this->clock() >= $contentionDeadline) {
                    throw new RuntimeException('Both network workers were not observed waiting on the organization lock.');
                }
                usleep(10000);
            } while (true);
            DB::commit();
            while (count($statuses) !== 2) {
                $this->reap($pids, $statuses);
                if (count($statuses) === 2) {
                    break;
                }
                if ($this->clock() >= $deadline) {
                    throw new RuntimeException('Network worker completion deadline exceeded.');
                }
                usleep(10000);
            }
            $workers = [];
            foreach ($pids as $index => $pid) {
                $workers[$index] = [...$this->read($prefix.'-result-'.$index.'.json'),
                    'exit_code' => pcntl_wifexited($statuses[$index]) ? pcntl_wexitstatus($statuses[$index]) : null];
                if ($workers[$index]['process_pid'] !== $pid || $workers[$index]['pg_backend_pid'] !== $backends[$index]) {
                    throw new RuntimeException('Worker process or backend identity changed.');
                }
            }

            return ['coordinator_pg_backend_pid' => $coordinator, 'observed_waiting_workers' => $blocked,
                'duration_ms' => (int) round(($this->clock() - $started) * 1000), 'workers' => $workers];
        } finally {
            try {
                if (DB::connection()->transactionLevel() > 0) {
                    DB::rollBack();
                }
            } finally {
                $errors = $this->stopWorkers(array_values($pids));
                if ($errors !== []) {
                    throw new RuntimeException(implode('; ', $errors));
                }
            }
        }
    }

    private function worker(int $index, string $prefix, callable $action): never
    {
        $backend = null;
        $attempts = 0;
        $exit = 1;
        try {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, function (): void {
                throw new RuntimeException('Network worker alarm deadline exceeded.');
            });
            pcntl_alarm(self::CASE_SECONDS + 5);
            DB::purge('pgsql');
            DB::statement("SET statement_timeout = '15s'");
            DB::statement("SET lock_timeout = '12s'");
            DB::statement("SET idle_in_transaction_session_timeout = '20s'");
            $backend = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            Http::preventStrayRequests();
            Http::fake(function () use (&$attempts) {
                $attempts++;
                throw new RuntimeException('Remote I/O is forbidden in network/migration concurrency QA.');
            });
            $this->write($prefix.'-ready-'.$index.'.json', ['process_pid' => getmypid(), 'pg_backend_pid' => $backend]);
            $readyDeadline = $this->clock() + self::READY_SECONDS;
            while (! is_file($prefix.'-start.json')) {
                if ($this->clock() >= $readyDeadline) {
                    throw new RuntimeException('Network start barrier deadline exceeded.');
                }
                usleep(10000);
            }
            try {
                /** @var JsonResponse $response */
                $response = $action();
                $body = $response->getData(true);
                $result = ['ok' => true, 'response_status' => $response->getStatusCode(), 'record_id' => $body['data']['id'] ?? null];
            } catch (HttpExceptionInterface $e) {
                $result = ['ok' => true, 'response_status' => $e->getStatusCode(), 'record_id' => null];
            } catch (UniqueConstraintViolationException) {
                // Same status as bootstrap/app.php's API exception renderer.
                $result = ['ok' => true, 'response_status' => 409, 'record_id' => null];
            } catch (ValidationException) {
                $result = ['ok' => true, 'response_status' => 422, 'record_id' => null];
            }
            $exit = 0;
        } catch (Throwable $e) {
            $result = ['ok' => false, 'response_status' => null, 'record_id' => null,
                'error' => ['class' => get_class($e), 'message' => $e->getMessage()]];
        } finally {
            pcntl_alarm(0);
            DB::disconnect('pgsql');
        }
        $this->write($prefix.'-result-'.$index.'.json', ['process_pid' => getmypid(), 'pg_backend_pid' => $backend,
            'http_requests_attempted' => $attempts, ...$result]);
        exit($exit);
    }

    private function clock(): float
    {
        return hrtime(true) / 1e9;
    }

    private function reap(array $pids, array &$statuses): void
    {
        foreach ($pids as $index => $pid) {
            if (array_key_exists($index, $statuses)) {
                continue;
            }
            $waited = pcntl_waitpid($pid, $status, WNOHANG);
            if ($waited === $pid) {
                $statuses[$index] = $status;
                unset($this->processes[$pid]);
            } elseif ($waited === -1) {
                throw new RuntimeException('Could not observe a network worker.');
            }
        }
    }

    private function requireRunning(array $statuses, string $prefix): void
    {
        if ($statuses !== []) {
            $index = array_key_first($statuses);
            $path = $prefix.'-result-'.$index.'.json';
            $detail = is_file($path) ? $this->read($path) : [];
            throw new RuntimeException('Worker exited before lock contention: '.json_encode($detail, JSON_THROW_ON_ERROR));
        }
    }

    private function stopWorkers(array $pids): array
    {
        $remaining = array_values(array_filter($pids, fn (int $pid): bool => isset($this->processes[$pid])));
        foreach ([SIGTERM, SIGKILL] as $signal) {
            foreach ($remaining as $pid) {
                posix_kill($pid, $signal);
            }
            $deadline = $this->clock() + 2;
            while ($remaining !== [] && $this->clock() < $deadline) {
                foreach ($remaining as $index => $pid) {
                    $waited = pcntl_waitpid($pid, $status, WNOHANG);
                    if ($waited === $pid || $waited === -1) {
                        unset($remaining[$index], $this->processes[$pid]);
                    }
                }
                if ($remaining !== []) {
                    usleep(10000);
                }
            }
        }

        return array_map(fn (int $pid): string => 'Could not reap network worker '.$pid, $remaining);
    }

    private function write(string $path, array $data): void
    {
        $temporary = $path.'.tmp-'.getmypid();
        if (file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false || ! rename($temporary, $path)) {
            throw new RuntimeException('Could not persist private network race result.');
        }
    }

    private function read(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Could not read private network race result.');
        }

        return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    }

    public function cleanup(): array
    {
        $errors = $this->stopWorkers(array_keys($this->processes));
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }
        foreach ($this->organizations as $organization) {
            try {
                DB::transaction(function () use ($organization): void {
                    // Only organization IDs created by this process. Never truncate.
                    foreach (['legacy_import_keys', 'legacy_imports', 'provisioning_outbox', 'network_credentials',
                        'network_intents', 'installation_orders', 'invoices', 'audit_events', 'subscriptions',
                        'network_profile_mappings', 'ip_pools', 'nas_devices', 'routing_domains',
                        'product_revisions', 'products', 'service_locations', 'customer_accounts', 'organization_memberships'] as $table) {
                        DB::table($table)->where('organization_id', $organization)->delete();
                    }
                    DB::table('organizations')->where('id', $organization)->delete();
                });
            } catch (Throwable $e) {
                $errors[] = 'Synthetic organization cleanup failed: '.$e->getMessage();
            }
        }
        foreach ($this->users as $user) {
            try {
                DB::table('users')->where('id', $user)->delete();
            } catch (Throwable $e) {
                $errors[] = 'Synthetic user cleanup failed: '.$e->getMessage();
            }
        }
        foreach (glob($this->directory.'/*') ?: [] as $path) {
            if (! unlink($path)) {
                $errors[] = 'Private race result cleanup failed.';
            }
        }
        if (! rmdir($this->directory)) {
            $errors[] = 'Private race directory cleanup failed.';
        }
        try {
            if (DB::table('organizations')->whereIn('id', $this->organizations)->exists()
                || DB::table('users')->whereIn('id', $this->users)->exists()) {
                $errors[] = 'Synthetic organization or user remains.';
            }
        } catch (Throwable $e) {
            $errors[] = 'Fixture removal verification failed: '.$e->getMessage();
        }

        return ['ok' => $errors === [], 'organizations_created' => count($this->organizations),
            'users_created' => count($this->users), 'errors' => $errors];
    }
}

$harness = null;
$output = ['ok' => false, 'scope' => 'synthetic_network_migration_postgresql_concurrency'];
try {
    require __DIR__.'/../../vendor/autoload.php';
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $connection = DB::connection();
    $host = $connection->getConfig('host');
    if (! $app->environment('testing') || config('database.default') !== 'pgsql'
        || $connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== 'madn_test'
        || ! is_string($host) || ! str_starts_with($host, '/') || str_contains($host, ',')) {
        throw new RuntimeException('Refusing non-testing, non-socket or non-madn_test database.');
    }
    $actual = DB::selectOne('SELECT current_database() AS name, inet_server_addr() IS NULL AS local_socket');
    if ($actual->name !== 'madn_test' || ! $actual->local_socket) {
        throw new RuntimeException('Connected database is not the isolated socket QA target.');
    }
    foreach (['pcntl_fork', 'pcntl_waitpid', 'pcntl_async_signals', 'pcntl_signal', 'pcntl_alarm', 'posix_kill'] as $function) {
        if (! function_exists($function)) {
            throw new RuntimeException('Required process-control function unavailable: '.$function);
        }
    }
    umask(0077);
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $signal) {
        pcntl_signal($signal, function (int $caught): void {
            throw new RuntimeException('Network race interrupted by signal '.$caught.'.');
        });
    }
    config(['network.enabled' => false, 'network.discovery_enabled' => false, 'network.targets' => [], 'network.acs' => [],
        'network.organization_id' => null, 'tripay.enabled' => false]);
    Http::preventStrayRequests();
    DB::statement("SET statement_timeout = '15s'");
    DB::statement("SET lock_timeout = '8s'");
    $harness = new NetworkMigrationRaceHarness;
    $output = $harness->run();
} catch (Throwable $e) {
    $output['ok'] = false;
    $output['error'] = ['class' => get_class($e), 'message' => $e->getMessage()];
} finally {
    if ($harness !== null) {
        try {
            $output['cleanup'] = $harness->cleanup();
            $output['ok'] = $output['ok'] && $output['cleanup']['ok'];
        } catch (Throwable $e) {
            $output['ok'] = false;
            $output['cleanup'] = ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}

echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
exit($output['ok'] ? 0 : 1);
