<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import type { Quotation } from '@sales/types';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import PageHeader from '@core/Components/PageHeader.vue';
import SearchableSelect from '@core/Components/SearchableSelect.vue';
import StatusBadge from '@core/Components/StatusBadge.vue';
import { formatCurrency, formatDate } from '@core/Utils/format';
import StaticTable from '@core/Components/StaticTable.vue';
import { useConfirm } from '@core/Composables/useConfirm';
const { confirm } = useConfirm();
defineProps<{ quotation:Quotation }>();
// SQA-085 — the sent/accepted pipeline stages existed in routes+service but had zero UI.
async function sendQ(id:number){ if(await confirm({ title: 'Send this quotation?', description: 'The customer will see it as sent.', confirmLabel: 'Send' })) router.post(route('sales.quotations.send', id), {}, {preserveScroll:true}); }
async function acceptQ(id:number){ if(await confirm({ title: 'Accept this quotation?', description: 'It can then be converted to an order.', confirmLabel: 'Accept' })) router.post(route('sales.quotations.accept', id), {}, {preserveScroll:true}); }
// E2E BUG-014: conversion needs a fulfilling warehouse, but the old button POSTed without one —
// the server rejected it and the error never surfaced, so every click failed silently. The dialog
// collects the warehouse first; the button stays disabled until one is picked.
const converting = ref(false);
const warehouseId = ref<number | null>(null);
function openConvert(){ warehouseId.value = null; converting.value = true; }
function convert(id:number){
    if (!warehouseId.value) return;
    converting.value = false;
    router.post(route('sales.quotations.convert', id), { warehouse_id: warehouseId.value });
}
</script>
<template>
  <AdminLayout :breadcrumbs="[{ title: 'Sales & POS' }, { title: 'Quotations', href: route('sales.quotations.index') }, { title: quotation.quotation_no }]">
    <Head :title="quotation.quotation_no" />    <PageHeader :title="quotation.quotation_no" :description="`${quotation.customer?.name} · ${formatDate(quotation.quotation_date)} → ${quotation.expiry_date?formatDate(quotation.expiry_date):'No expiry'} · ${formatCurrency(Number(quotation.total_amount))}`">
      <template #badge>
        <StatusBadge :label="quotation.status" :tone="quotation.status==='accepted'?'success':quotation.status==='sent'?'info':'warning'" />
      </template>
      <template #actions>
        <div class="flex gap-2">
            <Button v-if="quotation.status==='draft'" @click="sendQ(quotation.id)" size="sm" variant="outline">Send</Button>
            <Button v-if="quotation.status==='draft' || quotation.status==='sent'" @click="acceptQ(quotation.id)" size="sm" variant="outline">Accept</Button>
            <Button v-if="quotation.status==='sent' || quotation.status==='draft'" @click="openConvert" size="sm" class="bg-emerald-600 hover:bg-emerald-700">Convert to Order</Button>
            <Link :href="route('sales.quotations.edit', quotation.id)"><Button variant="outline" size="sm">Edit</Button></Link>
          </div>
      </template>


      <div class="bg-card border rounded-xl p-4">
        <h3 class="font-semibold mb-2">Items — {{ quotation.items.length }}</h3>
        <StaticTable
          :empty="!quotation?.items?.length"
          empty-title="No lines on this quotation"
          empty-description="Items quoted on this document appear here."
        >
          <thead class="bg-muted/40 text-xs uppercase"><tr><th class="px-3 py-2 text-left">Product</th><th class="px-3 py-2 text-center">Qty</th><th class="px-3 py-2 text-right">Price</th><th class="px-3 py-2 text-right">Total</th></tr></thead>
          <tbody class="divide-y"><tr v-for="it in quotation.items" :key="it.id"><td class="px-3 py-2">{{ it.product_name }}</td><td class="px-3 py-2 text-center font-mono">{{ it.qty }}</td><td class="px-3 py-2 text-right font-mono">{{ formatCurrency(Number(it.unit_price)) }}</td><td class="px-3 py-2 text-right font-mono font-bold">{{ formatCurrency(Number(it.line_total)) }}</td></tr></tbody>
        </StaticTable>
          </div>
    </PageHeader>
    <Dialog :open="converting" @update:open="(v: boolean) => !v && (converting = false)">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Convert to order</DialogTitle>
                <DialogDescription>Which warehouse will fulfil {{ quotation.quotation_no }}? Stock reservations are raised there.</DialogDescription>
            </DialogHeader>
            <SearchableSelect v-model="warehouseId" endpoint="/inventory/api/options/warehouses" placeholder="Select a warehouse" />
            <DialogFooter>
                <Button variant="outline" @click="converting = false">Cancel</Button>
                <Button :disabled="!warehouseId" class="bg-emerald-600 hover:bg-emerald-700" @click="convert(quotation.id)">Convert to Order</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
  </AdminLayout>
</template>
