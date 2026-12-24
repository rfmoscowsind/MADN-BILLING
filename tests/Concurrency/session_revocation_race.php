<?php

use App\Http\Controllers\AuthController;
use App\Http\Middleware\IdentitySessionValid;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// libpq applies these bounds to every initial connection and reconnect, including workers.
putenv('PGCONNECT_TIMEOUT=5');
putenv('PGOPTIONS=-c statement_timeout=8000 -c lock_timeout=5000');

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function qaRequire(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function qaGuard(): void
{
    qaRequire(app()->environment('testing'), 'Testing environment is required.');
    qaRequire(config('database.default') === 'pgsql', 'PostgreSQL is required.');
    qaRequire(DB::connection()->getDatabaseName() === 'madn_test', 'Dedicated madn_test database is required.');
    $host = config('database.connections.pgsql.host');
    qaRequire(is_string($host) && str_starts_with($host, '/'), 'A private Unix socket is required.');
    $settings = DB::selectOne("SELECT current_setting('listen_addresses') AS addresses, current_setting('statement_timeout') AS statement_timeout, current_setting('lock_timeout') AS lock_timeout");
    qaRequire($settings->addresses === '', 'Socket-only PostgreSQL is required.');
    qaRequire($settings->statement_timeout === '8s' && $settings->lock_timeout === '5s', 'Bounded PostgreSQL statements and lock waits are required.');
    qaRequire(Schema::hasTable('identity_session_revocations'), 'Apply the revocation migration first.');
    config(['session.driver' => 'database', 'session.encrypt' => false, 'cache.default' => 'array']);
}

function qaHandler(): DatabaseSessionHandler
{
    return new DatabaseSessionHandler(DB::connection(), 'sessions', 120, app());
}

function qaRequest(User $user, string $sessionId): Request
{
    $session = new Store('session-revocation-concurrency-qa', qaHandler(), $sessionId, 'json');
    $session->start();
    $request = Request::create('/api/v1/me');
    $request->setLaravelSession($session);
    $request->setUserResolver(fn () => $user);

    return $request;
}

function qaStatus(callable $operation): int
{
    try {
        return $operation()->getStatusCode();
    } catch (HttpExceptionInterface $exception) {
        return $exception->getStatusCode();
    }
}

function qaProtected(User $user, string $sessionId): int
{
    return qaStatus(fn () => (new IdentitySessionValid)->handle(qaRequest($user, $sessionId), fn () => new Response('allowed')));
}

function qaWait(callable $ready, int $seconds = 12): void
{
    $deadline = hrtime(true) + $seconds * 1000000000;
    while (! $ready()) {
        qaRequire(hrtime(true) < $deadline, 'Timed out waiting for the bounded worker barrier.');
        usleep(10000);
    }
}

function qaJson(string $path, array $data): void
{
    $json = json_encode($data, JSON_THROW_ON_ERROR);
    qaRequire(file_put_contents($path.'.tmp', $json, LOCK_EX) === strlen($json), 'Could not write the private worker result.');
    qaRequire(chmod($path.'.tmp', 0600), 'Could not protect the private worker result.');
    qaRequire(rename($path.'.tmp', $path), 'Could not publish the private worker result.');
}

function qaRemoveDirectory(string $directory): bool
{
    $files = glob($directory.'/*');
    if ($files === false) {
        return false;
    }
    $removed = true;
    foreach ($files as $file) {
        if (! @unlink($file)) {
            $removed = false;
        }
    }
    if (! @rmdir($directory)) {
        $removed = false;
    }

    return $removed && ! is_dir($directory);
}

function qaWorkerExited($worker): bool
{
    $status = proc_get_status($worker);

    return is_array($status) && $status['running'] === false;
}

function qaStopWorker($worker, array $pipes): bool
{
    $stopped = ! is_resource($worker);
    if (! $stopped) {
        $stopped = qaWorkerExited($worker);
        if (! $stopped) {
            proc_terminate($worker);
            try {
                qaWait(fn () => qaWorkerExited($worker), 2);
                $stopped = true;
            } catch (Throwable) {
                proc_terminate($worker, 9);
                try {
                    qaWait(fn () => qaWorkerExited($worker), 2);
                    $stopped = true;
                } catch (Throwable) {
                    // Do not call blocking proc_close for a process still reported running.
                }
            }
        }
    }
    $closed = true;
    foreach ($pipes as $pipe) {
        if (is_resource($pipe) && ! fclose($pipe)) {
            $closed = false;
        }
    }
    if ($stopped && is_resource($worker)) {
        proc_close($worker);
    }

    return $stopped && $closed;
}

function qaFailure(Throwable $exception): array
{
    return [
        'ok' => false, 'class' => get_class($exception),
        'message' => get_class($exception) === RuntimeException::class ? $exception->getMessage() : 'Framework/database failure; no connection details emitted.',
    ];
}

if (($argv[1] ?? '') === 'worker') {
    $directory = null;
    try {
        qaGuard();
        $input = json_decode(stream_get_contents(STDIN, 4096), true, 512, JSON_THROW_ON_ERROR);
        $directory = $input['directory'];
        qaRequire(is_string($directory) && is_dir($directory) && str_starts_with(basename($directory), 'madn-session-race-'), 'Private race directory is required.');
        $user = User::query()->findOrFail($input['user']);
        qaRequire($user->name === $input['fixture_name'] && str_starts_with($user->name, 'Synthetic Session Overlap '), 'Only this run synthetic identity is allowed.');
        $id = $input['session'];
        qaRequire(is_string($id) && preg_match('/^[a-f0-9]{40}$/D', $id) === 1, 'Invalid synthetic session reference.');
        qaRequire(DB::table('sessions')->where('id', $id)->where('user_id', $user->id)->exists(), 'Synthetic session is missing.');
        Auth::setUser($user);
        $loaded = qaHandler();
        $payload = $loaded->read($id);
        qaRequire($payload !== '' && qaProtected($user, $id) === 200, 'The captured session must initially be valid.');
        $backend = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        qaJson($directory.'/ready.json', ['backend_pid' => $backend, 'initial_protected_status' => 200]);
        qaWait(fn () => is_file($directory.'/release'));
        qaRequire(DB::table('identity_session_revocations')->where('session_ref', hash('sha256', $id))->exists(), 'Revocation must commit before writeback.');
        qaRequire(! DB::table('sessions')->where('id', $id)->exists(), 'Session row must be absent before writeback.');

        // The actual loaded Laravel handler keeps exists=true: UPDATE 0 does not reinsert.
        $loaded->write($id, $payload);
        $ordinaryRecreated = DB::table('sessions')->where('id', $id)->exists();
        qaRequire(! $ordinaryRecreated, 'Loaded handler unexpectedly recreated the session.');

        // Separately model a fresh handler writing the retained payload after deletion.
        // This proves durable denial if a row is recreated; it is not the ordinary loaded-handler path.
        $fresh = qaHandler();
        $fresh->write($id, $payload);
        $recreated = DB::table('sessions')->where('id', $id)->where('user_id', $user->id)->exists();
        qaRequire($recreated, 'The fresh handler must recreate the held payload for the regression.');
        $status = qaProtected($user->fresh(), $id);
        qaRequire($status === 401, 'Recreated session reached protected handling.');
        qaJson($directory.'/result.json', [
            'ok' => true, 'backend_pid' => $backend, 'initial_protected_status' => 200,
            'loaded_handler_recreated_row' => $ordinaryRecreated,
            'fresh_handler_recreated_row' => $recreated, 'protected_status_after_recreation' => $status,
            'marker_retained' => DB::table('identity_session_revocations')->where('session_ref', hash('sha256', $id))->exists(),
        ]);
        exit(0);
    } catch (Throwable $exception) {
        if (is_string($directory) && is_dir($directory)) {
            qaJson($directory.'/result.json', qaFailure($exception));
        }
        exit(1);
    }
}

$directory = null;
$worker = null;
$pipes = [];
$userIds = [];
$results = [];
$output = ['ok' => false];
$cleanupDetails = ['worker_stopped' => true, 'database' => true, 'temporary_files' => true];

try {
    qaGuard();
    $nonce = bin2hex(random_bytes(8));
    $fixtureName = 'Synthetic Session Overlap '.$nonce;
    foreach (['subject', 'foreign'] as $label) {
        $user = User::create([
            'name' => $fixtureName, 'phone' => '+628'.sprintf('%010d', random_int(0, 9999999999)),
            'password' => Hash::make(bin2hex(random_bytes(24))),
        ]);
        $userIds[] = $user->id;
        $user->forceFill(['phone_verified_at' => now()])->save();
        $users[$label] = $user;
    }
    foreach (['current', 'revoke', 'logout', 'foreign'] as $label) {
        $ids[$label] = bin2hex(random_bytes(20));
        $owner = $users[$label === 'foreign' ? 'foreign' : 'subject'];
        DB::table('sessions')->insert([
            'id' => $ids[$label], 'user_id' => $owner->id, 'last_activity' => now()->timestamp,
            'payload' => base64_encode(json_encode(['auth_version' => $owner->auth_version, 'mfa_authenticated' => false], JSON_THROW_ON_ERROR)),
        ]);
    }
    $parentBackend = (int) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
    $controller = new AuthController;
    $user = $users['subject'];
    Auth::setUser($user);
    $scope = [
        'current_revoke_status' => qaStatus(fn () => $controller->revokeSession(qaRequest($user, $ids['current']), hash('sha256', $ids['current']))),
        'foreign_revoke_status' => qaStatus(fn () => $controller->revokeSession(qaRequest($user, $ids['current']), hash('sha256', $ids['foreign']))),
    ];
    qaRequire($scope === ['current_revoke_status' => 409, 'foreign_revoke_status' => 404], 'Current or foreign session scope changed.');

    foreach (['revoke', 'logout'] as $action) {
        $directory = sys_get_temp_dir().'/madn-session-race-'.$nonce.'-'.$action;
        qaRequire(mkdir($directory, 0700), 'Could not create private worker directory.');
        $worker = proc_open([PHP_BINARY, __FILE__, 'worker'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        qaRequire(is_resource($worker), 'Could not start the independent worker.');
        $input = json_encode([
            'directory' => $directory, 'user' => $user->id,
            'fixture_name' => $fixtureName, 'session' => $ids[$action],
        ], JSON_THROW_ON_ERROR);
        qaRequire(fwrite($pipes[0], $input) === strlen($input), 'Could not send the complete private worker input.');
        fclose($pipes[0]);
        unset($pipes[0]);
        qaWait(fn () => is_file($directory.'/ready.json') || is_file($directory.'/result.json'));
        qaRequire(is_file($directory.'/ready.json'), 'Worker failed before the overlap barrier.');
        $ready = json_decode(file_get_contents($directory.'/ready.json'), true, 512, JSON_THROW_ON_ERROR);
        qaRequire($ready['backend_pid'] !== $parentBackend, 'Worker must use a different PostgreSQL connection.');
        Auth::setUser($user);
        $response = $action === 'revoke'
            ? $controller->revokeSession(qaRequest($user, $ids['current']), hash('sha256', $ids[$action]))
            : $controller->logout(qaRequest($user, $ids[$action]));
        qaRequire($response->getStatusCode() === 200, 'Revocation action failed.');
        qaRequire(! DB::table('sessions')->where('id', $ids[$action])->exists(), 'Revocation did not delete the target row.');
        qaRequire(touch($directory.'/release'), 'Could not release the private worker barrier.');
        qaWait(fn () => is_file($directory.'/result.json'));
        $result = json_decode(file_get_contents($directory.'/result.json'), true, 512, JSON_THROW_ON_ERROR);
        $results[$action] = $result;
        qaWait(fn () => qaWorkerExited($worker));
        $cleanupDetails['worker_stopped'] = qaStopWorker($worker, $pipes);
        $pipes = [];
        $worker = null;
        qaRequire($cleanupDetails['worker_stopped'], 'Could not finish independent worker cleanup.');
        qaRequire($result['ok'] === true && $result['marker_retained'] === true, 'Worker overlap check failed.');
        qaRequire(qaProtected($user, $ids['current']) === 200, 'Other session of the same identity was revoked.');
        qaRequire(qaProtected($users['foreign'], $ids['foreign']) === 200, 'Foreign identity session was revoked.');
        $removed = qaRemoveDirectory($directory);
        $cleanupDetails['temporary_files'] = $cleanupDetails['temporary_files'] && $removed;
        qaRequire($removed, 'Could not remove all private worker files.');
        $directory = null;
    }
    $output = [
        'ok' => true, 'scope' => $scope, 'parent_backend_pid' => $parentBackend,
        'cases' => $results, 'cases_passed' => count($results), 'cases_failed' => 0,
        'same_user_other_session_status' => 200, 'foreign_session_status' => 200,
        'socket_only' => true, 'database' => 'madn_test',
        'statement_timeout_ms' => 8000, 'lock_timeout_ms' => 5000, 'connect_timeout_seconds' => 5,
        'evidence_kind' => 'independent PostgreSQL connections with actual session handlers and protected middleware; not a live HTTP server test',
    ];
} catch (Throwable $exception) {
    $output = [...qaFailure($exception), 'cases' => $results];
} finally {
    $workerStopped = qaStopWorker($worker, $pipes);
    $cleanupDetails['worker_stopped'] = $cleanupDetails['worker_stopped'] && $workerStopped;
    try {
        if ($userIds !== []) {
            DB::transaction(function () use ($userIds): void {
                DB::table('audit_events')->whereIn('actor_id', $userIds)->delete();
                DB::table('users')->whereIn('id', $userIds)->delete();
            });
            $cleanupDetails['database'] = ! DB::table('users')->whereIn('id', $userIds)->exists()
                && ! DB::table('sessions')->whereIn('user_id', $userIds)->exists()
                && ! DB::table('identity_session_revocations')->whereIn('user_id', $userIds)->exists();
        }
    } catch (Throwable) {
        $cleanupDetails['database'] = false;
    }
    if (is_string($directory) && is_dir($directory)) {
        // Keep private evidence if an unexpected still-running worker may write to it.
        $removed = $cleanupDetails['worker_stopped'] && qaRemoveDirectory($directory);
        $cleanupDetails['temporary_files'] = $cleanupDetails['temporary_files'] && $removed;
    }
}

$cleanup = ! in_array(false, $cleanupDetails, true);
$output['cleanup_details'] = $cleanupDetails;
$output['cleanup'] = $cleanup;
$output['ok'] = ($output['ok'] ?? false) && $cleanup;
echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
exit($output['ok'] ? 0 : 1);
