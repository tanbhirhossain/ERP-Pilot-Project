<?php

namespace Modules\INVENTORY\Services;

use Illuminate\Support\Facades\DB;
use Modules\ACCOUNTS\DTO\JournalData;
use Modules\ACCOUNTS\DTO\JournalLineData;
use Modules\ACCOUNTS\Interfaces\AccountsPostingProviderInterface;
use Modules\ACCOUNTS\Support\ChartOfAccounts;
use Modules\INVENTORY\DTO\StockMoveData;
use Modules\INVENTORY\Interfaces\InventoryStockProviderInterface;
use Modules\INVENTORY\Models\Kit;
use Modules\INVENTORY\Models\Product;

class KitService
{
    public function nextNo(): string
    {
        $last = Kit::withTrashed()->orderByDesc('id')->value('kit_no');
        $n = $last ? (int) preg_replace('/\D/', '', $last) : 0;

        return 'KIT-'.str_pad((string) ($n + 1), 5, '0', STR_PAD_LEFT);
    }

    public function create(array $data): Kit
    {
        // SQA-081 — same self-BOM guard as the form's `different:product_id` rule, so
        // non-HTTP callers (imports, jobs) cannot create a product that consumes itself.
        foreach ($data['items'] ?? [] as $it) {
            if ((int) ($data['product_id'] ?? 0) > 0 && (int) ($it['component_product_id'] ?? 0) === (int) $data['product_id']) {
                throw new \DomainException('A kit cannot list its finished product as a component.');
            }
        }

        return DB::transaction(function () use ($data): Kit {
            $data['kit_no'] = $this->nextNo();
            $data['status'] = 'draft';
            $data['created_by'] = auth()->id();
            $items = $data['items'] ?? [];
            unset($data['items']);
            // compute total component cost from current valuation
            $valuation = app(ValuationService::class);
            $total = 0;
            foreach ($items as &$it) {
                $prod = Product::find($it['component_product_id']);
                $cost = $prod ? (float) $valuation->getUnitCost($prod->id, null, $data['warehouse_id']) : 0;
                $it['unit_cost'] = $cost;
                $it['line_cost'] = $cost * (float) $it['required_qty'];
                $total += $it['line_cost'];
            }
            unset($it);
            $data['total_component_cost'] = $total;
            $data['unit_cost'] = $data['qty_to_produce'] > 0 ? $total / (float) $data['qty_to_produce'] : 0;
            $kit = Kit::create($data);
            foreach ($items as $it) {
                $kit->items()->create($it);
            }

            return $kit->fresh(['items.component', 'product', 'warehouse']);
        });
    }

    public function complete(Kit $kit): Kit
    {
        if (! $kit->isDraft() && $kit->status !== 'in_progress') {
            throw new \DomainException('Only draft/in_progress kitting can be completed');
        }

        return DB::transaction(function () use ($kit): Kit {
            $kit->load(['items.component', 'product']);
            // 1) consume components (OUT)
            $stockProvider = app()->bound(InventoryStockProviderInterface::class) ? app(InventoryStockProviderInterface::class) : null;
            if (! $stockProvider) {
                throw new \DomainException('Stock provider missing');
            }
            $valuation = app(ValuationService::class);
            $totalCost = 0;
            foreach ($kit->items as $ki) {
                if ($ki->is_optional && (float) $ki->required_qty <= 0) {
                    continue;
                }
                $unitCost = (float) $valuation->getUnitCost($ki->component_product_id, null, $kit->warehouse_id);
                // fallback to snapshot if valuation zero
                $unitCost = $unitCost > 0 ? $unitCost : (float) $ki->unit_cost;
                // SQA-080 — consume through moveStock, not deductStock, so the finished good
                // costs what actually left the shelf. deductStock returns void, so the build
                // used to price production at the pre-read average while FIFO relieved the
                // layers — minting phantom value on every mixed-base build.
                $move = $stockProvider->moveStock(new StockMoveData(
                    productId: $ki->component_product_id,
                    variantId: null,
                    warehouseId: $kit->warehouse_id,
                    locationId: null,
                    qty: (float) $ki->required_qty,
                    direction: 'out',
                    unitCost: $unitCost,
                    referenceType: 'kit_component',
                    referenceNo: $kit->kit_no,
                ));
                $actualUnit = (float) $ki->required_qty > 0 ? (float) $move->total_cost / (float) $ki->required_qty : 0;
                $ki->update(['unit_cost' => $actualUnit, 'line_cost' => (float) $move->total_cost, 'consumed_qty' => $ki->required_qty]);
                $totalCost += (float) $move->total_cost;
            }
            $unitCost = $kit->qty_to_produce > 0 ? $totalCost / (float) $kit->qty_to_produce : 0;
            // 2) produce finished kit (IN)
            $stockProvider->restock([[
                'product_id' => $kit->product_id, 'warehouse_id' => $kit->warehouse_id, 'qty' => (float) $kit->qty_to_produce, 'unit_cost' => $unitCost,
            ]], $kit->kit_no, 'kit_production');
            $kit->update(['status' => 'completed', 'total_component_cost' => $totalCost, 'unit_cost' => $unitCost, 'qty_produced' => $kit->qty_to_produce, 'completed_by' => auth()->id(), 'completed_at' => now()]);
            // 3) Journal — only when the chart separates kit output from component inventory.
            //
            // Both legs used to resolve to `accounts.defaults.inventory_code`, so the entry was
            // Dr Inventory / Cr Inventory for the same amount: it netted to zero, recorded no value
            // transfer, and grossed up *both* sides of the inventory ledger by the component cost on
            // every build, which is what a reader of that ledger mistakes for movement. A conversion
            // between two stocks the chart holds in one account has no journal to write, and the
            // stock ledger already carries both legs against this kit number — `kit_component` out
            // and `kit_production` in — so nothing is lost by not writing one.
            //
            // Configure `accounts.defaults.kit_output_code` (a WIP or finished-goods account) and
            // the conversion posts for real: Dr kit output, Cr inventory. Pinned by
            // `KitConversionPostingTest`, which asserts both halves — no journal by default, and a
            // balanced transfer to the configured account when one exists.
            $outputCode = config('accounts.defaults.kit_output_code');
            $invCode = config('accounts.defaults.inventory_code', '1200');

            if ($totalCost > 0 && app()->bound(AccountsPostingProviderInterface::class)
                && filled($outputCode) && $outputCode !== $invCode) {
                $posting = app(AccountsPostingProviderInterface::class);
                $purpose = "kit production {$kit->kit_no}";
                // The kit has already been produced and the components consumed above, so a missing
                // account cannot mean "post nothing and carry on".
                $outputId = ChartOfAccounts::requireId($posting, $outputCode, $purpose);
                $invId = ChartOfAccounts::requireId($posting, $invCode, $purpose);
                $lines = [
                    new JournalLineData(accountId: $outputId, debit: $totalCost, description: "Kit production {$kit->kit_no} → {$kit->product->sku}"),
                    new JournalLineData(accountId: $invId, credit: $totalCost, description: "Kit components consumed {$kit->kit_no}"),
                ];
                $dto = new JournalData(journalDate: now()->toDateString(), type: 'JV', referenceNo: $kit->kit_no, narration: "Kitting {$kit->kit_no} {$kit->product->name} x{$kit->qty_to_produce}", lines: $lines, sourceType: 'kit', sourceId: $kit->id);
                $posting->postJournal($dto);
            }

            return $kit->fresh(['items.component', 'product']);
        });
    }

    public function cancel(Kit $kit): Kit
    {
        if ($kit->status === 'completed') {
            throw new \DomainException('Completed kit cannot be cancelled');
        }
        $kit->update(['status' => 'cancelled']);

        return $kit;
    }
}
