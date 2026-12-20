<?php

namespace Modules\PURCHASE\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\ACCOUNTS\DTO\JournalData;
use Modules\ACCOUNTS\DTO\JournalLineData;
use Modules\ACCOUNTS\Interfaces\AccountsPostingProviderInterface;
use Modules\ACCOUNTS\Support\ChartOfAccounts;
use Modules\CORE\Support\DataTableQuery;
use Modules\INVENTORY\Interfaces\InventoryStockProviderInterface;
use Modules\INVENTORY\Interfaces\InventoryValuationProviderInterface;
use Modules\INVENTORY\Models\Product;
use Modules\PARTNER\Services\PartnerBalanceService;
use Modules\PURCHASE\Interfaces\PurchaseReturnRepositoryInterface;
use Modules\PURCHASE\Models\PurchaseReturn;

class PurchaseReturnService
{
    public function __construct(private readonly PurchaseReturnRepositoryInterface $repo) {}

    public function paginate(DataTableQuery $dt): LengthAwarePaginator
    {
        return $this->repo->paginate($dt);
    }

    public function exportBuilder(DataTableQuery $dt): Builder
    {
        return $this->repo->exportBuilder($dt);
    }

    public function findOrFail(int $id): PurchaseReturn
    {
        return $this->repo->findOrFail($id);
    }

    public function create(array $data): PurchaseReturn
    {
        return $this->repo->create($this->enrichTotals($data));
    }

    public function update(PurchaseReturn $r, array $data): PurchaseReturn
    {
        return $this->repo->update($r, $this->enrichTotals($data));
    }

    public function delete(PurchaseReturn $r): void
    {
        $this->repo->delete($r);
    }

    public function post(PurchaseReturn $ret): PurchaseReturn
    {
        if (! $ret->isDraft()) {
            throw new \DomainException('Only draft can be posted.');
        }

        return DB::transaction(function () use ($ret): PurchaseReturn {
            $ret->load(['items.product', 'vendor']);
            // 1) Stock OUT (return to vendor)
            //
            // The units leave at what the shelf actually paid for them, not at the bill price. The
            // old call sent no unit_cost at all, so every purchase return wrote a zero-cost OUT
            // move while the stock card quietly relieved the weighted average: a 1 unit return of a
            // product held at 1,300 (bill price 1,250) took 1,300 off the shelf, credited the GL
            // for 1,250, and left the movement ledger showing 0. Stock, ledger and audit trail then
            // told three different stories about the same unit.
            $relievedValue = 0.0;
            if (app()->bound(InventoryStockProviderInterface::class)) {
                $provider = app(InventoryStockProviderInterface::class);
                $valuator = app()->bound(InventoryValuationProviderInterface::class)
                    ? app(InventoryValuationProviderInterface::class)
                    : null;
                $items = $ret->items->map(function ($it) use ($ret, $valuator) {
                    $cost = 0.0;
                    if ($valuator) {
                        $product = $it->product ?? Product::find($it->product_id);
                        $cost = (float) $valuator->getUnitCost($it->product_id, $it->variant_id, $ret->warehouse_id);
                        if ($product && $product->valuation_method === 'fifo' && app()->bound(\Modules\INVENTORY\Services\ValuationService::class)) {
                            $fifo = app(\Modules\INVENTORY\Services\ValuationService::class)
                                ->getFifoCost($it->product_id, $it->variant_id, $ret->warehouse_id, (float) $it->qty);
                            if ((float) ($fifo['unit_cost'] ?? 0) > 0.001) {
                                $cost = (float) $fifo['unit_cost'];
                            }
                        }
                    }

                    return [
                        'product_id' => $it->product_id,
                        'variant_id' => $it->variant_id,
                        'warehouse_id' => $ret->warehouse_id,
                        'qty' => (float) $it->qty,
                        'unit_cost' => $cost,
                    ];
                })->toArray();
                foreach ($items as $row) {
                    $relievedValue += (float) $row['qty'] * (float) $row['unit_cost'];
                }
                // deductStock = OUT
                $provider->deductStock($items, $ret->return_no, 'purchase_return');
            }
            // 2) Journal: AP Dr / Inventory Cr / VAT Input Cr (reverse of purchase bill)
            $journalId = null;
            if (app()->bound(AccountsPostingProviderInterface::class)) {
                $posting = app(AccountsPostingProviderInterface::class);
                $purpose = "purchase return {$ret->return_no}";
                $apCode = config('accounts.defaults.payable_code', '2100');
                $invCode = config('accounts.defaults.inventory_code', '1200');
                $vatCode = config('accounts.defaults.vat_input_code', '1330');

                // Both legs are mandatory, and the stock has already left the warehouse above —
                // skipping the journal left the goods gone and the payable untouched. The GRNI
                // lookup that used to sit here was dead: nothing in this method read it.
                $apId = ChartOfAccounts::requireId($posting, $apCode, $purpose);
                $invId = ChartOfAccounts::requireId($posting, $invCode, $purpose);

                $lines = [];
                $subtotal = (float) $ret->subtotal - (float) $ret->discount_amount;
                $vat = (float) $ret->vat_amount;
                $total = (float) $ret->total_amount;
                // AP Dr (debit note reduces payable)
                $lines[] = new JournalLineData(accountId: $apId, debit: $total, description: "Return {$ret->return_no} - {$ret->vendor?->name}");
                // Inventory Cr: the value the shelf let go of. When the bill price differs from the
                // carrying cost (a landed cost has since been capitalised, or older units averaged
                // in), the difference is the cost of the goods that left and belongs in COGS rather
                // than being invented on the inventory account.
                $invCredit = $relievedValue > 0.005 ? round((float) $relievedValue, 2) : round((float) $subtotal, 2);
                $lines[] = new JournalLineData(accountId: $invId, credit: $invCredit, description: "Return inventory {$ret->return_no}");
                // The bill says one price, the shelf carries another. Whichever way the gap falls it
                // is a cost of goods that left the building, so it closes against COGS and the
                // journal stays balanced without inventing an inventory adjustment.
                // The debit side is fixed by the bill: AP is debited the total and VAT is credited
                // its own share, so Inventory's credit is what makes the journal balance. A shelf
                // cost above the bill price leaves a debit to COGS (the goods cost more than the
                // vendor refunds); below it, a credit.
                $costGap = round($invCredit - (float) $subtotal, 2);
                if (abs($costGap) > 0.005) {
                    $cogsId = ChartOfAccounts::requireId($posting, config('accounts.defaults.cogs_code', '5001'), $purpose);
                    $lines[] = $costGap > 0
                        ? new JournalLineData(accountId: $cogsId, debit: $costGap, description: "Cost of goods returned {$ret->return_no}")
                        : new JournalLineData(accountId: $cogsId, credit: abs($costGap), description: "Cost of goods returned {$ret->return_no}");
                }
                // VAT Cr
                if ($vat > 0) {
                    $vatId = ChartOfAccounts::requireId($posting, $vatCode, $purpose);
                    $lines[] = new JournalLineData(accountId: $vatId, credit: $vat, description: "VAT on return {$ret->return_no}");
                }

                $dto = new JournalData(journalDate: $ret->return_date->format('Y-m-d'), type: 'PV', referenceNo: $ret->return_no, narration: "Purchase Return {$ret->return_no}", lines: $lines, partnerId: $ret->vendor_id, partnerType: 'vendor', sourceType: 'purchase_return', sourceId: $ret->id);
                $journalId = $posting->postJournal($dto)->id;
            }
            $ret->update(['status' => 'posted', 'journal_id' => $journalId, 'posted_by' => auth()->id(), 'posted_at' => now()]);
            // SQA-059 — the AP debit on a return reduces what we owe the vendor.
            if ($ret->vendor) {
                app(PartnerBalanceService::class)->adjustBalance($ret->vendor, -(float) $ret->total_amount, "Return {$ret->return_no} posted (-{$ret->total_amount})");
            }

            return $ret->fresh(['items', 'journal']);
        });
    }

    /**
     * SQA-070 — void a posted return: the exact inverse of post(). Stock comes back IN
     * at the cost the post relieved (read off its own OUT moves, so interleaving
     * receipts cannot skew the restoration), the AP debit-note journal is voided, the
     * vendor balance is restored, and the return is cancelled.
     */
    public function void(PurchaseReturn $ret): PurchaseReturn
    {
        if (! $ret->isPosted()) {
            throw new \DomainException('Only posted return can be voided.');
        }

        return DB::transaction(function () use ($ret): PurchaseReturn {
            $ret->load(['items.product', 'vendor']);
            // 1) Stock back IN (undo the post's OUT)
            if (app()->bound(InventoryStockProviderInterface::class)) {
                $relief = DB::table('inventory_stock_moves')
                    ->where('reference_no', $ret->return_no)
                    ->where('reference_type', 'purchase_return')
                    ->where('direction', 'out')
                    ->get()
                    ->keyBy(fn ($m) => $m->product_id.'|'.($m->variant_id ?? 0).'|'.$m->warehouse_id);
                $items = $ret->items->map(function ($it) use ($ret, $relief) {
                    $key = $it->product_id.'|'.($it->variant_id ?? 0).'|'.$ret->warehouse_id;
                    $qty = (float) $it->qty;
                    // Fallback when the post left no move row (provider was unbound then):
                    // the line's own net unit price. Never zero — a zero-cost IN would drag
                    // the moving average down.
                    $fallback = $qty > 0.0001
                        ? ((float) $it->line_total - (float) $it->vat_amount) / $qty
                        : 0;

                    return [
                        'product_id' => $it->product_id,
                        'variant_id' => $it->variant_id,
                        'warehouse_id' => $ret->warehouse_id,
                        'qty' => $qty,
                        'unit_cost' => (float) ($relief[$key]->unit_cost ?? $fallback),
                    ];
                })->toArray();
                app(InventoryStockProviderInterface::class)->restock($items, $ret->return_no, 'purchase_return_void');
            }
            // 2) Void the AP debit-note journal (same wrap-and-explain as GRN void: a
            // swallowed failure would leave the journal posted against a cancelled return
            // inside a transaction that could no longer roll back).
            if (! empty($ret->journal_id) && app()->bound(AccountsPostingProviderInterface::class)) {
                try {
                    app(AccountsPostingProviderInterface::class)
                        ->voidJournal($ret->journal_id, "Void return {$ret->return_no}", true);
                } catch (\Throwable $e) {
                    throw new \DomainException(
                        "Could not void the AP journal for {$ret->return_no}, so it was left as it was: {$e->getMessage()}",
                        0,
                        $e
                    );
                }
            }
            $ret->update(['status' => 'cancelled']);
            // 3) The void puts the payable back on the vendor (inverse of post's SQA-059).
            if ($ret->vendor) {
                app(PartnerBalanceService::class)->adjustBalance($ret->vendor, (float) $ret->total_amount, "Return {$ret->return_no} voided (+{$ret->total_amount})");
            }

            return $ret->fresh(['items', 'journal']);
        });
    }

    public function approve(PurchaseReturn $ret): PurchaseReturn
    {
        if (! $ret->isDraft()) {
            throw new \DomainException('Only draft can be approved.');
        }

        // Approval threshold logic not needed for returns
        return $ret;
    }

    private function enrichTotals(array $data): array
    {
        if (! isset($data['items']) || ! is_array($data['items'])) {
            return $data;
        }
        $subtotal = 0;
        $vat = 0;
        $discount = 0;
        foreach ($data['items'] as &$it) {
            if (empty($it['product_name']) && ! empty($it['product_id'])) {
                $p = Product::find($it['product_id']);
                if ($p) {
                    $it['product_name'] = $p->name;
                    $it['sku'] = $p->sku;
                }
            }
            $qty = (float) ($it['qty'] ?? 0);
            $price = (float) ($it['unit_price'] ?? 0);
            $discPct = (float) ($it['discount_pct'] ?? 0);
            $vatRate = (float) ($it['vat_rate'] ?? 0);
            $gross = $qty * $price;
            $discAmt = $gross * ($discPct / 100);
            $net = $gross - $discAmt;
            $vatAmt = $net * ($vatRate / 100);
            $it['discount_amount'] = $discAmt;
            $it['vat_amount'] = $vatAmt;
            $it['line_total'] = $net + $vatAmt;
            $subtotal += $gross;
            $discount += $discAmt;
            $vat += $vatAmt;
        }
        $data['subtotal'] = $subtotal;
        $data['discount_amount'] = $discount;
        $data['vat_amount'] = $vat;
        $data['total_amount'] = $subtotal - $discount + $vat;

        return $data;
    }
}
