<?php

namespace Modules\INVENTORY\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\CORE\Support\DataTableQuery;
use Modules\ACCOUNTS\DTO\JournalData;
use Modules\ACCOUNTS\DTO\JournalLineData;
use Modules\ACCOUNTS\Interfaces\AccountsPostingProviderInterface;
use Modules\ACCOUNTS\Support\ChartOfAccounts;
use Modules\INVENTORY\DTO\StockMoveData;
use Modules\INVENTORY\Interfaces\AdjustmentRepositoryInterface;
use Modules\INVENTORY\Models\Adjustment;
use Modules\INVENTORY\Models\Product;
use Modules\INVENTORY\Models\Stock;

class AdjustmentService
{
    public function __construct(private readonly AdjustmentRepositoryInterface $repo, private readonly StockService $stockService) {}

    public function paginate(DataTableQuery $dt): LengthAwarePaginator
    {
        return $this->repo->paginate($dt);
    }

    public function exportBuilder(DataTableQuery $dt): Builder
    {
        return $this->repo->exportBuilder($dt);
    }

    public function findOrFail(int $id): Adjustment
    {
        return $this->repo->findOrFail($id);
    }

    public function create(array $data): Adjustment
    {
        // SQA-075's lesson, applied to adjustments: the form's Unit Cost is optional, and a
        // blank one used to be stored as 0. A zero-cost increase raises the quantity with no
        // value behind it -- GL 1200 never moves (post() skips a zero net value), so the
        // subledger and the GL drift apart by the shelf value of the goods. Snapshot the
        // shelf cost (avg cost, product cost as fallback) onto every blank line, exactly as
        // transfers do.
        $items = $data['items'] ?? [];
        foreach ($items as &$it) {
            if (! empty($it['product_id']) && ($it['unit_cost'] ?? null) === null) {
                $it['unit_cost'] = $this->sourceUnitCost((int) $it['product_id'], $it['variant_id'] ?? null, (int) ($data['warehouse_id'] ?? 0));
            }
        }
        unset($it);
        $data['items'] = $items;

        return $this->repo->create($data);
    }

    private function sourceUnitCost(int $productId, mixed $variantId, int $warehouseId): float
    {
        $avg = Stock::where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->where('warehouse_id', $warehouseId)->value('avg_cost');
        if ($avg !== null && (float) $avg > 0) {
            return (float) $avg;
        }

        return (float) (Product::whereKey($productId)->value('cost_price') ?? 0);
    }

    public function update(Adjustment $a, array $data): Adjustment
    {
        return $this->repo->update($a, $data);
    }

    public function delete(Adjustment $a): void
    {
        $this->repo->delete($a);
    }

    public function approve(Adjustment $adj): Adjustment
    {
        if (! $adj->canApprove()) {
            throw new \DomainException('Cannot approve in status: '.$adj->status);
        }
        // SQA-083 — segregation of duties: an adjustment moves stock value (and GL 1200
        // since SQA-078), so the creator cannot approve their own. Ask a second user.
        if ($adj->created_by !== null && (int) $adj->created_by === (int) auth()->id()) {
            throw new \DomainException('You cannot approve your own adjustment. Ask another user to approve it.');
        }
        $adj->update(['status' => 'approved', 'approved_by' => auth()->id(), 'approved_at' => now()]);

        return $adj;
    }

    public function post(Adjustment $adj): Adjustment
    {
        if (! $adj->canPost()) {
            throw new \DomainException('Adjustment must be approved before posting. Current: '.$adj->status);
        }

        return DB::transaction(function () use ($adj): Adjustment {
            // SQA-078 — signed stock value moved, from the moves themselves (a FIFO decrease
            // relieves layer cost, not the item's snapshot, so only the recorded moves tell
            // the truth about what GL 1200 must absorb).
            $netValue = 0.0;
            foreach ($adj->items as $item) {
                $isIncrease = $adj->type === 'increase' || $adj->type === 'found';
                $direction = ($item->qty >= 0) ? ($isIncrease ? 'in' : 'out') : ($isIncrease ? 'out' : 'in');
                // qty sign handling: stored as positive for increase, negative or positive for decrease — we treat absolute
                $qty = abs((float) $item->qty);
                if ($qty == 0) {
                    continue;
                }
                $move = $this->stockService->move(new StockMoveData(
                    productId: $item->product_id,
                    variantId: $item->variant_id,
                    warehouseId: $adj->warehouse_id,
                    locationId: $item->location_id,
                    qty: $qty,
                    direction: $direction,
                    unitCost: (float) $item->unit_cost,
                    referenceType: 'adjustment',
                    referenceNo: $adj->adjustment_no,
                    reason: $adj->reason,
                ));
                $netValue += ($direction === 'in' ? 1 : -1) * (float) $move->total_cost;
            }
            // Every other stock-moving flow posts its GL leg; adjustments used to move value
            // with no journal, diverging the subledger from GL 1200 on every post. Increases
            // are Dr Inventory / Cr adjustment gain, decreases mirror into the loss account.
            // A missing account cannot mean "post nothing and carry on" — the stock has
            // already moved above, so requireId throws and rolls the whole post back.
            if (abs($netValue) > 0.005 && app()->bound(AccountsPostingProviderInterface::class)) {
                $posting = app(AccountsPostingProviderInterface::class);
                $purpose = "stock adjustment {$adj->adjustment_no}";
                $invId = ChartOfAccounts::requireId($posting, config('accounts.defaults.inventory_code', '1200'), $purpose);
                if ($netValue > 0) {
                    $gainId = ChartOfAccounts::requireId($posting, config('accounts.defaults.adjustment_gain_code', '4910'), $purpose);
                    $lines = [
                        new JournalLineData(accountId: $invId, debit: $netValue, description: "Stock adjustment {$adj->adjustment_no} — {$adj->type}"),
                        new JournalLineData(accountId: $gainId, credit: $netValue, description: "Stock adjustment gain {$adj->adjustment_no}"),
                    ];
                } else {
                    $lossId = ChartOfAccounts::requireId($posting, config('accounts.defaults.adjustment_loss_code', '5610'), $purpose);
                    $lines = [
                        new JournalLineData(accountId: $lossId, debit: -$netValue, description: "Stock adjustment loss {$adj->adjustment_no}"),
                        new JournalLineData(accountId: $invId, credit: -$netValue, description: "Stock adjustment {$adj->adjustment_no} — {$adj->type}"),
                    ];
                }
                $dto = new JournalData(journalDate: now()->toDateString(), type: 'JV', referenceNo: $adj->adjustment_no, narration: "Stock Adjustment {$adj->adjustment_no} ({$adj->type}): {$adj->reason}", lines: $lines, sourceType: 'adjustment', sourceId: $adj->id);
                $posting->postJournal($dto);
            }
            $adj->update(['status' => 'posted', 'posted_by' => auth()->id(), 'posted_at' => now()]);

            return $adj;
        });
    }

    public function cancel(Adjustment $adj, ?string $reason = null): Adjustment
    {
        if (in_array($adj->status, ['posted', 'cancelled'], true)) {
            throw new \DomainException('Cannot cancel posted/cancelled adjustment.');
        }
        $adj->update(['status' => 'cancelled', 'notes' => ($adj->notes ? $adj->notes."\n" : '').'Cancelled: '.($reason ?? 'No reason')]);

        return $adj;
    }
}
