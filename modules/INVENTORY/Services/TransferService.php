<?php

namespace Modules\INVENTORY\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\CORE\Support\DataTableQuery;
use Modules\INVENTORY\DTO\StockMoveData;
use Modules\INVENTORY\Interfaces\TransferRepositoryInterface;
use Modules\INVENTORY\Models\Transfer;
use Modules\INVENTORY\Models\Product;
use Modules\INVENTORY\Models\Stock;
use Modules\INVENTORY\Models\StockMove;

class TransferService
{
    public function __construct(private readonly TransferRepositoryInterface $repo, private readonly StockService $stockService) {}

    public function paginate(DataTableQuery $dt): LengthAwarePaginator
    {
        return $this->repo->paginate($dt);
    }

    public function exportBuilder(DataTableQuery $dt): Builder
    {
        return $this->repo->exportBuilder($dt);
    }

    public function findOrFail(int $id): Transfer
    {
        return $this->repo->findOrFail($id);
    }

    public function create(array $data): Transfer
    {
        // SQA-075 — the form rarely sends a cost, and a zero-cost line used to sail through
        // ship AND receive, booking the destination at 0 while the source relieved real
        // value. Snapshot the source shelf cost (product cost as fallback) onto every line
        // that arrives without one; ship() re-resolves it at actual relief time below.
        // NOTE: the loop must run over a plain variable — foreach by reference over a
        // `$data['items'] ?? []` expression binds to a temporary and the snapshot is lost.
        $items = $data['items'] ?? [];
        foreach ($items as &$it) {
            if (! empty($it['product_id']) && (float) ($it['unit_cost'] ?? 0) <= 0) {
                $it['unit_cost'] = $this->sourceUnitCost((int) $it['product_id'], $it['variant_id'] ?? null, (int) ($data['from_warehouse_id'] ?? 0));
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

    public function update(Transfer $t, array $data): Transfer
    {
        return $this->repo->update($t, $data);
    }

    public function delete(Transfer $t): void
    {
        $this->repo->delete($t);
    }

    public function ship(Transfer $transfer): Transfer
    {
        if (! $transfer->canShip()) {
            throw new \DomainException('Transfer cannot be shipped in current status: '.$transfer->status);
        }

        return DB::transaction(function () use ($transfer): Transfer {
            foreach ($transfer->items as $item) {
                // SQA-075 — legacy lines shipped before the create-time snapshot (or zeroed by
                // an edit) re-read the source shelf here rather than moving value at zero.
                $unitCost = (float) $item->unit_cost;
                if ($unitCost <= 0) {
                    $unitCost = $this->sourceUnitCost($item->product_id, $item->variant_id, $transfer->from_warehouse_id);
                }
                $move = $this->stockService->move(new StockMoveData(
                    productId: $item->product_id,
                    variantId: $item->variant_id,
                    warehouseId: $transfer->from_warehouse_id,
                    locationId: null,
                    qty: (float) $item->qty_requested,
                    direction: 'out',
                    unitCost: $unitCost,
                    referenceType: 'transfer',
                    referenceNo: $transfer->transfer_no,
                    reason: "Transfer {$transfer->transfer_no} shipped to {$transfer->toWarehouse?->name}",
                ));
                // FIFO resolves the relieved layers inside move() — keep what actually left, so
                // receive() books the destination at the same value that left the source.
                $item->update(['qty_shipped' => $item->qty_requested, 'unit_cost' => (float) $move->unit_cost]);
            }
            $transfer->update(['status' => 'in_transit', 'shipped_by' => auth()->id(), 'shipped_at' => now()]);

            return $transfer;
        });
    }

    public function receive(Transfer $transfer): Transfer
    {
        if (! $transfer->canReceive()) {
            throw new \DomainException('Transfer cannot be received in current status: '.$transfer->status);
        }

        return DB::transaction(function () use ($transfer): Transfer {
            foreach ($transfer->items as $item) {
                // SQA-075 — belt-and-braces for lines still at zero (shipped before the fix):
                // the OUT move under the same reference carried the relieved cost.
                $unitCost = (float) $item->unit_cost;
                if ($unitCost <= 0) {
                    $unitCost = (float) StockMove::where('reference_no', $transfer->transfer_no)
                        ->where('direction', 'out')->where('product_id', $item->product_id)
                        ->where('warehouse_id', $transfer->from_warehouse_id)
                        ->when($item->variant_id, fn ($q) => $q->where('variant_id', $item->variant_id), fn ($q) => $q->whereNull('variant_id'))
                        ->orderByDesc('id')->value('unit_cost');
                }
                $this->stockService->move(new StockMoveData(
                    productId: $item->product_id,
                    variantId: $item->variant_id,
                    warehouseId: $transfer->to_warehouse_id,
                    locationId: null,
                    qty: (float) $item->qty_shipped ?: (float) $item->qty_requested,
                    direction: 'in',
                    unitCost: $unitCost,
                    referenceType: 'transfer',
                    referenceNo: $transfer->transfer_no,
                    reason: "Transfer {$transfer->transfer_no} received from {$transfer->fromWarehouse?->name}",
                ));
                $item->update(['qty_received' => $item->qty_shipped ?: $item->qty_requested]);
            }
            $transfer->update(['status' => 'received', 'received_by' => auth()->id(), 'received_at' => now()]);

            return $transfer;
        });
    }

    public function cancel(Transfer $transfer, ?string $reason = null): Transfer
    {
        if (! $transfer->canCancel()) {
            throw new \DomainException('Cannot cancel in status: '.$transfer->status);
        }

        return DB::transaction(function () use ($transfer, $reason): Transfer {
            // SQA-077 — cancelling an in-transit transfer must return the shipped stock to
            // the source: otherwise the relieved qty/cost vanishes (source gave it up, the
            // destination never books it). Drafts have nothing shipped, so nothing to restock.
            foreach ($transfer->items as $item) {
                $returnQty = (float) $item->qty_shipped - (float) $item->qty_received;
                if ($returnQty <= 0) {
                    continue;
                }
                $unitCost = (float) $item->unit_cost;
                if ($unitCost <= 0) {
                    $unitCost = (float) StockMove::where('reference_no', $transfer->transfer_no)
                        ->where('direction', 'out')->where('product_id', $item->product_id)
                        ->where('warehouse_id', $transfer->from_warehouse_id)
                        ->when($item->variant_id, fn ($q) => $q->where('variant_id', $item->variant_id), fn ($q) => $q->whereNull('variant_id'))
                        ->orderByDesc('id')->value('unit_cost');
                }
                $this->stockService->move(new StockMoveData(
                    productId: $item->product_id,
                    variantId: $item->variant_id,
                    warehouseId: $transfer->from_warehouse_id,
                    locationId: null,
                    qty: $returnQty,
                    direction: 'in',
                    unitCost: $unitCost,
                    referenceType: 'transfer_cancel',
                    referenceNo: $transfer->transfer_no,
                    reason: "Transfer {$transfer->transfer_no} cancelled, stock returned to {$transfer->fromWarehouse?->name}",
                ));
            }
            $transfer->update(['status' => 'cancelled', 'notes' => ($transfer->notes ? $transfer->notes."\n" : '').'Cancelled: '.($reason ?? 'No reason')]);

            return $transfer;
        });
    }
}
