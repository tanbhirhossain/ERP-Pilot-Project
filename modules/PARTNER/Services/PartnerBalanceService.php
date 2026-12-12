<?php

namespace Modules\PARTNER\Services;

use Illuminate\Support\Facades\DB;
use Modules\PARTNER\Models\Partner;

/**
 * Recalculates cached current_balance from ledger.
 * Phase 1: from opening_balance only (no ACCOUNTS yet).
 * Phase 3: will sum voucher_lines where partner_id = ?.
 */
class PartnerBalanceService
{
    public function recalculate(Partner $partner): Partner
    {
        // SQA-059 (Phase 3): balance from posted documents — opening + bills − payments − returns.
        // Same basis as the incremental adjustBalance() calls in the purchase flows, so a
        // recalculation always agrees with the running balance. Vendor-side only: customer (AR)
        // documents live in the sales flows and are untouched here.
        if ($partner->type !== 'vendor') {
            // No customer-side document flows maintain this yet — the opening is the balance.
            $partner->update(['current_balance' => $partner->opening_balance]);

            return $partner->fresh();
        }
        $bills = (float) DB::table('purchase_bills')->where('vendor_id', $partner->id)->where('status', 'posted')->sum('total_amount');
        $payments = (float) DB::table('purchase_payments')->where('vendor_id', $partner->id)->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'void'))->sum('amount');
        $returns = (float) DB::table('purchase_returns')->where('vendor_id', $partner->id)->where('status', 'posted')->sum('total_amount');
        $partner->update(['current_balance' => (float) $partner->opening_balance + $bills - $payments - $returns]);

        return $partner->fresh();
    }

    public function recalculateAll(): int
    {
        $count = 0;
        Partner::query()->lazyById(200, 'id')->each(function (Partner $p) use (&$count): void {
            $this->recalculate($p);
            $count++;
        });

        return $count;
    }

    public function adjustBalance(Partner $partner, float $amount, string $description = ''): Partner
    {
        return DB::transaction(function () use ($partner, $amount, $description): Partner {
            $partner->increment('current_balance', $amount);
            $partner->activities()->create([
                'user_id' => auth()->id(),
                'action' => 'balance_adjusted',
                'description' => $description ?: "Balance adjusted by {$amount}",
                'properties' => ['amount' => $amount, 'new_balance' => (float) $partner->fresh()->current_balance],
            ]);

            return $partner->fresh();
        });
    }
}
