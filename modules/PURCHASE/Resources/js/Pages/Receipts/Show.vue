<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import type { GoodsReceipt } from '@purchase/types';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import PageHeader from '@core/Components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import StatusBadge from '@core/Components/StatusBadge.vue';
import { formatCurrency, formatDate } from '@core/Utils/format';
import { FileText } from 'lucide-vue-next';
import StaticTable from '@core/Components/StaticTable.vue';
import { confirmDialog } from '@core/Composables/useConfirm';
import { computed, ref } from 'vue';
const props = defineProps<{ receipt: GoodsReceipt; canManage: boolean; canPost: boolean; canVoid: boolean; canBill?: boolean; canReturn?: boolean; hasActiveBill?: boolean }>();
const page = usePage() as any;
const flashError = computed(() => page.props.flash?.error);
const posting = ref(false);
async function confirmReceipt() {
  if (posting.value) return;
  if (!await confirmDialog({ title: 'Confirm receipt?', description: 'This posts stock IN and the GRNI accrual.' })) return;
  router.post(route('purchase.receipts.post', props.receipt.id), {}, {
    onStart: () => { posting.value = true; }, onFinish: () => { posting.value = false; },
  });
}
function tone(s:string){ if(s==='posted') return 'success'; if(s==='draft') return 'warning'; return 'neutral'; }
async function voidReceipt() {
  // SQA-056 — voiding reverses stock OUT and voids the GRNI journal: never one click.
  if (!await confirmDialog({ title: `Void ${props.receipt.receipt_no}?`, description: 'This reverses the stock IN and voids the GRNI accrual journal. A billed GRN cannot be voided — void its bill first.' })) return;
  router.post(route('purchase.receipts.void', props.receipt.id), {});
}
async function askDelete() {
  // SQA-058 — a draft never moved stock or the ledger, so deleting it only removes the
  // draft + lines. The repository re-checks draft-only; posted GRNs void instead.
  if (!await confirmDialog({ title: `Delete ${props.receipt.receipt_no}?`, description: 'The draft and its lines are removed. This cannot be undone.', confirmLabel: 'Delete', danger: true })) return;
  router.delete(route('purchase.receipts.destroy', props.receipt.id));
}
</script>
<template>
  <AdminLayout :breadcrumbs="[{ title: 'Purchase' }, { title: 'Goods Receipts (GRN)', href: route('purchase.receipts.index') }, { title: receipt.receipt_no }]">
    <Head :title="receipt.receipt_no" />
    <PageHeader
      :title="`Goods receipt ${receipt.receipt_no}`"
      :description="`Vendor: ${receipt.vendor?.name ?? '—'} · WH: ${receipt.warehouse?.name ?? '—'} · ${formatDate(receipt.receipt_date)}`"
      :icon="FileText"
    >
    <div class="space-y-4">
      <p v-if="flashError" role="alert" class="rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ flashError }}</p>
      <p v-if="receipt.status === 'draft'" class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-sm">This is a draft. Stock is not received until it is confirmed. <span v-if="!canPost">You need receipt-post permission to confirm.</span></p>
      <div class="bg-card border rounded-xl shadow-sm p-4">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 class="text-xl font-bold font-mono">{{ receipt.receipt_no }} <StatusBadge :label="receipt.status" :tone="tone(receipt.status)" class="ml-2"/></h1>
            <p class="text-sm text-muted-foreground">Vendor: {{ receipt.vendor?.name }} · WH: {{ receipt.warehouse?.name }} · {{ formatDate(receipt.receipt_date) }} <span v-if="receipt.order">· PO: {{ receipt.order.order_no }}</span></p>
            <p class="text-sm">Total: <span class="font-mono font-bold">{{ formatCurrency(Number(receipt.total_amount)) }}</span></p>
          </div>
          <div class="flex gap-2">
            <Link v-if="canManage && receipt.status === 'draft'" :href="route('purchase.receipts.edit', receipt.id)"><Button variant="outline" size="sm">Edit</Button></Link>
            <Button v-if="canManage && receipt.status === 'draft'" size="sm" variant="ghost" class="text-destructive hover:text-destructive" title="Delete this draft GRN" @click="askDelete">Delete</Button>
            <Button v-if="receipt.status==='draft' && canPost" size="sm" :disabled="posting" @click="confirmReceipt">{{ posting ? 'Confirming…' : 'Confirm Receive — Stock IN' }}</Button>
            <!-- A live bill already moved this GRN's accrual into AP; the service refuses the void then. -->
            <Button v-if="receipt.status==='posted' && canVoid && !hasActiveBill" size="sm" variant="destructive" @click="voidReceipt">Void — Reverse Stock</Button>
            <span v-else-if="receipt.status==='posted' && canVoid && hasActiveBill" class="text-xs text-muted-foreground self-center">Void the bill first to reverse this receipt</span>
            <Link v-if="receipt.status==='posted' && canBill" :href="route('purchase.bills.create', { receipt_id: receipt.id })"><Button size="sm" variant="outline">Create Bill</Button></Link>
            <Link v-if="receipt.status==='posted' && canReturn" :href="route('purchase.returns.create', { receipt_id: receipt.id })"><Button size="sm" variant="outline">Return</Button></Link>
          </div>
        </div>
        <p v-if="receipt.notes" class="mt-2 text-sm bg-muted/30 rounded p-2">{{ receipt.notes }}</p>
      </div>
      <div class="bg-card border rounded-xl shadow-sm p-4">
        <h3 class="font-semibold mb-2">Items</h3>
        <StaticTable
          :empty="!receipt?.items?.length"
          empty-title="No lines on this receipt"
          empty-description="Items received on this goods receipt appear here."
        >
          <thead><tr class="border-b text-muted-foreground"><th class="text-left py-2">Product</th><th class="text-right">Qty</th><th class="text-right">Price</th><th class="text-right">Total</th></tr></thead>
          <tbody><tr v-for="it in receipt.items" :key="it.id" class="border-b"><td class="py-2"><div class="font-medium">{{ it.product_name }}</div><div class="text-xs text-muted-foreground font-mono">{{ it.sku }}</div></td><td class="text-right font-mono">{{ it.qty }}</td><td class="text-right font-mono">{{ formatCurrency(Number(it.unit_price)) }}</td><td class="text-right font-mono font-bold">{{ formatCurrency(Number(it.line_total)) }}</td></tr></tbody>
        </StaticTable>
      </div>
    </div>
    </PageHeader>
  </AdminLayout>
</template>
