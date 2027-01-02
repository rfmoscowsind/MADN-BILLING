<?php

namespace App;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Isolation
{
    public static function dashboard(): array
    {
        abort_unless(BillingMode::simulator(), 404);

        $testId = (int) config('billing.isolation_test_subscription_id');
        $scenarios = DB::table('qa_scenarios')->get()->keyBy('subscription_id');
        $rows = Trial::preview()['rows'];

        foreach ($rows as $row) {
            $scenario = $scenarios->get($row->id);
            $row->test_account = $testId > 0 && (int) $row->id === $testId;
            $row->isolation_state = match (true) {
                $scenario?->blocked === true => 'Isolir simulasi',
                $scenario?->payment === 'PENDING' => 'Pembayaran simulasi diproses',
                $scenario?->payment === 'PAID' => 'Akses simulasi dibuka',
                default => 'Akses aktif',
            };
            $row->simulation_payment = $scenario?->payment ?? null;
            $row->can_isolate = $row->test_account
                && !$row->hold
                && !$scenario?->blocked
                && !in_array($scenario?->payment, ['PENDING', 'PAID'], true);
            $row->can_pay = $row->test_account && $scenario?->blocked === true
                && !in_array($scenario?->payment, ['PENDING', 'PAID'], true);
            $row->can_reset = $row->test_account && $scenario !== null;
        }

        $events = DB::table('qa_isolation_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.subscription_id', $testId)
            ->orderByDesc('e.occurred_at')->limit(20)
            ->get(['e.event', 'e.due_date', 'e.occurred_at', 'u.name as actor']);

        return [
            'date' => CarbonImmutable::now('Asia/Jakarta')->toDateString(),
            'test_subscription_id' => $testId,
            'rows' => $rows,
            'events' => $events,
            'execution' => 'qa_simulation',
        ];
    }

    public static function act(Request $request, int $id, int $actor): array
    {
        abort_unless(BillingMode::simulator(), 404);
        $testId = (int) config('billing.isolation_test_subscription_id');
        abort_unless($testId > 0 && $id === $testId, 403, 'Aksi hanya tersedia untuk akun uji QA.');

        $action = $request->validate([
            'action' => 'required|in:simulate_h2,simulate_payment,reset',
        ])['action'];

        return DB::transaction(function () use ($id, $actor, $action) {
            $service = DB::table('subscriptions')->where('id', $id)->lockForUpdate()->first();
            abort_unless($service, 404);

            if ($action === 'reset') {
                $scenario = DB::table('qa_scenarios')->where('subscription_id', $id)->lockForUpdate()->first();
                if ($scenario?->payment === 'PENDING') {
                    abort(409, 'Pembayaran simulasi masih diproses.');
                }
                DB::table('qa_scenarios')->where('subscription_id', $id)->delete();
                self::event($id, $actor, 'simulation_reset', $service->due_date);
                return ['ok' => true, 'action' => $action];
            }

            $devices = DB::table('devices')->where('subscription_id', $id)->whereNotNull('bound_at')->get();
            abort_unless($devices->count() === 1
                && $devices[0]->method === 'PPPoE'
                && is_string($devices[0]->identity)
                && trim($devices[0]->identity) !== ''
                && DB::table('devices')->where('identity', $devices[0]->identity)->whereNotNull('bound_at')->count() === 1,
                409, 'Binding PPPoE akun uji harus tunggal dan unik.');

            $quote = QaCycle::quotes()->where('sub.id', $id)->first();
            abort_unless($quote && $quote->invoice_id && $quote->due_date && (int) $quote->price > 0,
                409, 'Tagihan terbuka akun uji belum siap.');
            if ($quote->invoice_id && DB::table('transfer_proofs')->where('invoice_id', $quote->invoice_id)->whereNull('reviewed_at')->exists()) {
                abort(409, 'Bukti transfer sedang diperiksa.');
            }

            $scenario = DB::table('qa_scenarios')->where('subscription_id', $id)->lockForUpdate()->first();

            if ($action === 'simulate_h2') {
                abort_if($scenario?->payment === 'PENDING', 409, 'Pembayaran simulasi masih diproses.');
                abort_if($scenario?->payment === 'PAID', 409, 'Tagihan simulasi sudah dibayar. Reset skenario untuk mengulang.');
                $due = CarbonImmutable::parse($quote->due_date, 'Asia/Jakarta');
                DB::table('qa_scenarios')->updateOrInsert(
                    ['subscription_id' => $id],
                    ['scheduled' => true, 'clock_date' => $due->addDays(2)->toDateString(),
                     'blocked' => false, 'updated_at' => now()]
                );
                QaCycle::tick(false);
                self::event($id, $actor, 'simulated_isolation', $due->toDateString());
                return ['ok' => true, 'action' => $action];
            }

            abort_unless($scenario?->blocked === true, 409, 'Akun uji belum terisolir dalam simulasi.');
            abort_if(in_array($scenario->payment, ['PENDING', 'PAID'], true), 409, 'Pembayaran simulasi sudah berjalan.');
            DB::table('qa_scenarios')->where('subscription_id', $id)->update([
                'payment' => 'PENDING',
                'dispatch_at' => now()->addSeconds(6),
                'reference' => (string) Str::uuid(),
                'amount' => (int) $quote->price,
                'updated_at' => now(),
            ]);
            self::event($id, $actor, 'payment_queued', $quote->due_date);
            return ['ok' => true, 'action' => $action];
        });
    }

    private static function event(int $subscription, int $actor, string $event, ?string $due): void
    {
        DB::table('qa_isolation_events')->insert([
            'subscription_id' => $subscription,
            'actor_id' => $actor,
            'event' => $event,
            'due_date' => $due,
            'occurred_at' => now(),
        ]);
    }
}
