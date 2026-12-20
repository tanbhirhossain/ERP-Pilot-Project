<?php

namespace Modules\SALES\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\CORE\Support\DataTableQuery;
use Modules\INVENTORY\Interfaces\InventoryStockProviderInterface;
use Modules\INVENTORY\Models\Product;
use Modules\SALES\Interfaces\OrderRepositoryInterface;
use Modules\SALES\Models\Order;
use Modules\SALES\Support\LinePricer;

class OrderService
{
    public function __construct(private readonly OrderRepositoryInterface $repo) {}

    public function paginate(DataTableQuery $dt): LengthAwarePaginator
    {
        return $this->repo->paginate($dt);
    }

    public function exportBuilder(DataTableQuery $dt): Builder
    {
        return $this->repo->exportBuilder($dt);
    }

    public function findOrFail(int $id): Order
    {
        return $this->repo->findOrFail($id);
    }

    public function create(array $data): Order
    {
        return $this->repo->create($this->enrichTotals($data));
    }

    public function update(Order $o, array $data): Order
    {
        return $this->repo->update($o, $this->enrichTotals($data));
    }

    public function delete(Order $o): void
    {
        // SQA-090 — deleting a confirmed order used to soft-delete it while its reservation
        // stayed on the shelf forever, permanently understating available stock. Cancel first
        // (which releases the reservation), then delete the record.
        if ($o->invoices()->exists() || $o->deliveries()->exists()) {
            throw new \DomainException("Order {$o->order_no} has invoices or deliveries and cannot be deleted.");
        }
        if (! in_array($o->status, ['draft', 'cancelled'], true)) {
            throw new \DomainException("Order {$o->order_no} is {$o->status} — cancel it first to release its reserved stock, then delete.");
        }
        $this->repo->delete($o);
    }

    public function confirm(Order $order): Order
    {
        if (! $order->isConfirmable()) {
            throw new \DomainException('Order not confirmable (must be draft).');
        }

        // Credit control (Phase 1): a confirmed order is a promise to deliver on
        // credit, so it must respect the same limit the POS counter applies.
        // Before the transaction: a refusal must not leave reserved stock behind.
        if (config('sales.credit.enforce_on_order', true)) {
            app(CreditControlService::class)
                ->assertWithinLimit($order->customer_id, (float) $order->total_amount, 'sales order');
        }

        return DB::transaction(function () use ($order): Order {
            // check stock availability via INVENTORY provider
            if (config('sales.stock.reserve_on_order', true) && app()->bound(InventoryStockProviderInterface::class)) {
                $provider = app(InventoryStockProviderInterface::class);
                $order->load('items');
                $items = $order->items->map(fn ($it) => ['product_id' => $it->product_id, 'variant_id' => $it->variant_id, 'warehouse_id' => $order->warehouse_id, 'qty' => (float) $it->qty])->toArray();
                $provider->reserveStock($items, $order->order_no, 'sales_order');
            }
            $order->update(['status' => 'confirmed', 'confirmed_by' => auth()->id(), 'confirmed_at' => now()]);

            return $order->fresh();
        });
    }

    public function cancel(Order $order): Order
    {
        // SQA-089 — cancelling is now a UI path for confirmed orders, so the guards have to be
        // complete: re-cancelling (or cancelling a closed order) would release stock twice, and
        // a delivered order's reservation was already released at delivery — releasing again
        // would free a *different* order's units from the shared pool. Delivered goods unwind
        // through sales returns, not cancellation.
        if (! in_array($order->status, ['draft', 'confirmed'], true)) {
            throw new \DomainException("Order {$order->order_no} is {$order->status} — only draft or confirmed orders can be cancelled.");
        }
        if ($order->invoices()->exists()) {
            throw new \DomainException('Order with invoices cannot be cancelled.');
        }
        if ($order->deliveries()->exists()) {
            throw new \DomainException("Order {$order->order_no} has deliveries — return the delivered goods instead of cancelling.");
        }

        return DB::transaction(function () use ($order): Order {
            // release reserved if any
            if (app()->bound(InventoryStockProviderInterface::class)) {
                $provider = app(InventoryStockProviderInterface::class);
                $order->load('items');
                $items = $order->items->map(fn ($it) => ['product_id' => $it->product_id, 'variant_id' => $it->variant_id, 'warehouse_id' => $order->warehouse_id, 'qty' => (float) $it->qty])->toArray();
                try {
                    $provider->releaseReservation($items, $order->order_no);
                } catch (\Throwable $e) {
                    // Was swallowed: the next line cancelled the order while its stock stayed reserved,
                    // permanently understating what is available to sell and never surfacing anywhere.
                    // OrderController::cancel() already catches DomainException and flashes it.
                    throw new \DomainException("Could not release the reserved stock for {$order->order_no}, so it was left uncancelled: {$e->getMessage()}", 0, $e);
                }
            }
            $order->update(['status' => 'cancelled']);

            return $order->fresh();
        });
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
                    $it['uom_id'] = $it['uom_id'] ?? $p->uom_id;
                }
            }
            // Contract/tier pricing when no explicit price was typed (Phase 1).
            LinePricer::apply($it, isset($data['customer_id']) ? (int) $data['customer_id'] : null, $data['order_date'] ?? null);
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
