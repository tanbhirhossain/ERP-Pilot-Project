<?php

namespace Modules\SALES\Support;

use Modules\SALES\Models\OrderItem;

/**
 * E2E BUG-016: deliveries and invoices raised from an order never carried
 * `order_item_id` on their lines, so the shipped/invoiced pools (which join
 * strictly on that key) were empty and the invoice deducted stock a delivery
 * had already carried out — phantom shortages plus doubled COGS.
 *
 * The linker heals the chain at write time: any line missing an explicit link
 * is attached to the first same-product order line whose remaining room
 * covers the FULL line quantity. Partial fits are deliberately left unlinked —
 * a split line keeps the planners' product-level candidate matching, which
 * already handles multi-line orders correctly, while a wrong single link
 * would pin the line to one order line's room and refuse legal quantities.
 *
 * Room is a create-time courtesy, not a reservation: post-time planners
 * re-verify everything, so two drafts racing the same room fail loudly at
 * post instead of corrupting stock silently.
 */
final class OrderLineLinker
{
    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public static function link(int $orderId, array $items, string $mode): array
    {
        $roomColumn = $mode === 'deliver' ? 'qty_delivered' : 'qty_invoiced';

        $lines = OrderItem::query()
            ->where('order_id', $orderId)
            ->orderBy('id')
            ->get(['id', 'product_id', 'variant_id', 'qty', 'qty_invoiced', 'qty_delivered']);

        if ($lines->isEmpty()) {
            return $items;
        }

        $room = [];
        foreach ($lines as $ol) {
            $room[$ol->id] = max(0.0, (float) $ol->qty - (float) $ol->{$roomColumn});
        }

        foreach ($items as &$it) {
            if (! empty($it['order_item_id'])) {
                $id = (int) $it['order_item_id'];
                if (isset($room[$id])) {
                    $room[$id] = max(0.0, $room[$id] - (float) ($it['qty'] ?? 0));
                }
                continue;
            }

            $pid = (int) ($it['product_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $vid = $it['variant_id'] ?? null;
            $need = (float) ($it['qty'] ?? 0);
            if ($need <= 0) {
                continue;
            }

            foreach ($lines as $ol) {
                if ((int) $ol->product_id !== $pid || ($ol->variant_id ?? null) != $vid) {
                    continue;
                }
                if (($room[$ol->id] ?? 0) + 0.0001 >= $need) {
                    $it['order_item_id'] = $ol->id;
                    $room[$ol->id] -= $need;
                    break;
                }
            }
        }
        unset($it);

        return $items;
    }
}
