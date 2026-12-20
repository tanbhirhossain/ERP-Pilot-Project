<script setup lang="ts">
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { ShoppingBag, Plus, Eye } from 'lucide-vue-next';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import PageHeader from '@core/Components/PageHeader.vue';
import DataTable, { type DataTableColumn } from '@core/Components/DataTable.vue';
import StatusBadge from '@core/Components/StatusBadge.vue';

import { formatCurrency } from '@core/Utils/format';
const props = defineProps<{ orders?: any, receipts?: any, bills?: any }>();
const data = computed(() => props.orders ?? props.receipts ?? props.bills);
const columns: DataTableColumn[] = [
  {key:'order_no',label:'Order No',sortable:true},
  {key:'vendor',label:'Vendor'},
  {key:'total_amount',label:'Total',align:'right'},
  {key:'status',label:'Status',align:'center',sortable:true},
  {key:'actions',label:'',align:'right',exportable:false,width:'6rem'},
];
function tone(s:string){ if(['posted','received','confirmed'].includes(s)) return 'success'; if(s==='draft') return 'warning'; if(s==='cancelled') return 'danger'; return 'neutral'; }
</script>
<template>
  <AdminLayout :breadcrumbs="[{title:'Purchase'},{title:'Purchase Orders'}]">
    <Head title="Purchase Orders" />
    <PageHeader title="Purchase Orders" description="Vendor → PO → Confirmed → GRN → Bill" :icon="ShoppingBag" :actions="[{ label:'New Purchase Order', route:'purchase.orders.create', icon: Plus }]">
    <DataTable route-name="purchase.orders.index" title="Purchase Orders" :columns="columns" :rows="data.data" :meta="data.meta" search-placeholder="Search...">
      <template #cell-order_no="{row}"><span class="font-mono text-xs font-bold px-1.5 py-0.5 rounded bg-amber-500/10 text-amber-700">{{ row.order_no }}</span></template>
      <template #cell-vendor="{row}"><span class="text-sm">{{ row.vendor?.name || '—' }}</span></template>
      <template #cell-total_amount="{row}"><span class="font-mono font-bold">{{ formatCurrency(Number(row.total_amount)) }}</span></template>
      <template #cell-status="{row}"><StatusBadge :label="row.status" :tone="tone(row.status)" /></template>
      <template #cell-actions="{row}"><Link :href="route('purchase.orders.show', row.id)" class="size-8 grid place-items-center rounded-md hover:bg-accent" title="View"><Eye class="size-4" /></Link></template>
    </DataTable>
      </PageHeader>
  </AdminLayout>
</template>