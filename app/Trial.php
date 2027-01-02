<?php

namespace App;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class Trial
{
    // A single PostgreSQL snapshot. Never enqueue network or messaging jobs.
    public static function preview(): array
    {
        $today = CarbonImmutable::today('Asia/Jakarta');
        $rows = DB::select(<<<'SQL'
            WITH open_bills AS (
              SELECT i.*, EXISTS (SELECT FROM transfer_proofs t WHERE t.invoice_id=i.id AND reviewed_at IS NULL) pending
              FROM invoices i WHERE NOT EXISTS (SELECT FROM manual_payments m WHERE m.invoice_id=i.id)
            ), bindings AS (
              SELECT subscription_id, count(*) n,
                     bool_or(nullif(trim(identity),'') IS NULL OR copies>1) ambiguous
              FROM (SELECT *,count(*) OVER (PARTITION BY method,lower(trim(identity))) copies
                    FROM devices WHERE bound_at IS NOT NULL) d GROUP BY subscription_id
            )
            SELECT s.id,s.location,s.billing_mode,s.due_date scheduled,s.period_end,s.price,
                   u.name,u.email IS NOT NULL AND trim(u.email)<>'' email,trim(u.phone)<>'' phone,
                   b.n,b.ambiguous,min(i.due_date) due,count(i.id) bills,coalesce(sum(i.amount),0) amount,
                   bool_or(i.pending) pending,
                   bool_or(i.user_id<>s.user_id OR i.billing_mode<>s.billing_mode OR i.amount<=0
                     OR (s.billing_mode='prepaid' AND i.due_date<>s.due_date)) conflict
            FROM subscriptions s JOIN users u ON u.id=s.user_id
            LEFT JOIN bindings b ON b.subscription_id=s.id
            LEFT JOIN open_bills i ON i.subscription_id=s.id
            WHERE NOT u.is_admin
            GROUP BY s.id,u.id,b.n,b.ambiguous ORDER BY due NULLS LAST,s.id
        SQL);
        $targets = SmartDns::preview();
        $profiles = BillingMode::simulator() ? DB::table('qa_scenarios')->pluck('dns','subscription_id')->all() : [];
        foreach ($rows as $r) {
            $r->target = $targets[$r->id] ?? 'Belum terikat';
            $r->profile = $profiles[$r->id] ?? 'Belum dipilih';
            $pre = $r->billing_mode === 'prepaid';
            $r->issue = $pre && $r->scheduled
                ? CarbonImmutable::parse($r->scheduled,'Asia/Jakarta')->subDays(7)->toDateString()
                : $r->period_end;
            $r->hold = [];
            if (!$r->scheduled || !$r->issue || $r->price<=0) $r->hold[]='Periksa periode atau harga';
            if ($r->conflict) $r->hold[]='Tagihan berbeda dari langganan';
            if ($r->pending) $r->hold[]='Periksa bukti transfer';
            if ($r->issue && $r->issue <= $today->toDateString() && (!$pre || !$r->bills))
                $r->hold[]='Tagihan belum terbit';
            if ($r->n != 1 || $r->ambiguous) $r->hold[]='Periksa binding';
            $due = $r->due ? CarbonImmutable::parse($r->due,'Asia/Jakarta') : null;
            $r->cutoff = $due?->addDays(2)->toDateString();
            $r->action = match (true) {
                !$due => 'Menunggu periode',
                $today->gte($due->addDays(2)) => 'Isolir',
                $today->gt($due) => 'Tenggang',
                $today->eq($due) => 'Jatuh tempo',
                $today->eq($due->subDays(3)) => 'WA H−3',
                $today->eq($due->subDays(7)) => 'Email H−7',
                default => 'Belum jatuh tempo',
            };
            if ($r->action==='Email H−7' && !$r->email) $r->hold[]='Email kosong';
            if (in_array($r->action,['WA H−3','Isolir']) && !$r->phone) $r->hold[]='Telepon kosong';
            unset($r->phone,$r->email,$r->price,$r->ambiguous,$r->n,$r->pending,$r->conflict,$r->period_end);
        }
        return ['date'=>$today->toDateString(),'rows'=>$rows];
    }
}
