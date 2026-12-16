<?php

namespace App\Domain\Billing;

use App\Domain\Identity\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class InvoiceSettlement
{
    // Caller holds the organization lock and all invoice row locks.
    public static function eligible(int $organization, Collection $invoices): bool
    {
        foreach ($invoices as $invoice) {
            if ($invoice->paid_at !== null) {
                return false;
            }
            $sub = DB::table('subscriptions')->where('organization_id', $organization)->where('id', $invoice->subscription_id)->first();
            if (! $sub) {
                return false;
            }
            if ($invoice->kind === 'installation') {
                $order = DB::table('installation_orders')->where('organization_id', $organization)->where('subscription_id', $sub->id)->first();
                if ($sub->status !== 'pending_installation' || ! $order || $order->status !== 'awaiting_installation_payment'
                    || $order->installation_fee_idr !== $invoice->amount_idr) {
                    return false;
                }
            } else {
                return false;
            }
        }

        return true;
    }

    public static function allocate(int $organization, string $payment, Collection $invoices, ?string $actor): void
    {
        $now = now();
        foreach ($invoices as $invoice) {
            DB::table('payment_allocations')->insert([
                'organization_id' => $organization, 'payment_id' => $payment, 'invoice_id' => $invoice->id, 'amount_idr' => $invoice->amount_idr,
            ]);
            DB::table('invoices')->where('organization_id', $organization)->where('id', $invoice->id)
                ->update(['paid_at' => $now, 'updated_at' => $now]);
            if ($invoice->kind === 'installation') {
                DB::table('installation_orders')->where('organization_id', $organization)->where('subscription_id', $invoice->subscription_id)
                    ->update(['status' => 'ready_for_provisioning', 'version' => 3, 'updated_at' => $now]);
            }
            Audit::record('invoice.paid', $actor, $organization, $invoice->id, ['payment_id' => $payment]);
        }
    }
}
