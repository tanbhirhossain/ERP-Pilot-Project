<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Plus, Eye, Factory } from 'lucide-vue-next';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import PageHeader from '@core/Components/PageHeader.vue';
import DataTable, { type DataTableColumn } from '@core/Components/DataTable.vue';
import StatusBadge from '@core/Components/StatusBadge.vue';
import type { Paginator } from '@core/types';
import { formatDate } from '@core/Utils/format';
interface Row { id:number; kit_no:string; product?:{name:string}; warehouse?:{name:string}; qty_to_produce:number; total_component_cost:number; status:string; created_at:string }
// SQA-084 — DataTable like every sibling index (was a StaticTable: ?search=/sort ignored, no pager).
defineProps<{ kits: Paginator<Row> }>();
const columns: DataTableColumn[] = [
  {key:'kit_no',label:'Kit No',sortable:true},
  {key:'product',label:'Product (Kit)'},
  {key:'warehouse',label:'Warehouse'},
  {key:'qty_to_produce',label:'Qty',align:'center',sortable:true},
  {key:'total_component_cost',label:'Cost',align:'right',sortable:true},
  {key:'status',label:'Status',align:'center',sortable:true},
  {key:'created_at',label:'Date',sortable:true},
  {key:'actions',label:'',align:'right',exportable:false,width:'4rem'},
];
function tone(s:string){ if(s==='completed') return 'success'; if(s==='cancelled') return 'danger'; if(s==='draft') return 'warning'; return 'neutral'; }
</script>
<template>
  <AdminLayout :breadcrumbs="[{ title: 'Inventory' }, { title: 'Kits' }]">
    <Head title="Kits / BOM Production" />
    <PageHeader title="Kits / BOM" description="Consume components (FIFO cost) → produce finished kit." :icon="Factory" :actions="[{ label:'New Kit Order', route:'inventory.kits.create', icon: Plus }]">
    <DataTable route-name="inventory.kits.index" title="Kits" :columns="columns" :rows="kits.data" :meta="kits.meta" search-placeholder="Search kit no, product, status…">
      <template #cell-kit_no="{row}"><Link :href="route('inventory.kits.show', row.id)" class="font-mono text-sm font-semibold text-primary hover:underline">{{ row.kit_no }}</Link></template>
      <template #cell-product="{row}"><span class="text-sm">{{ row.product?.name || '—' }}</span></template>
      <template #cell-warehouse="{row}"><span class="text-sm">{{ row.warehouse?.name || '—' }}</span></template>
      <template #cell-status="{row}"><StatusBadge :label="row.status" :tone="tone(row.status)" /></template>
      <template #cell-created_at="{row}"><span class="text-xs text-muted-foreground">{{ formatDate(row.created_at) }}</span></template>
      <template #cell-actions="{row}"><div class="flex justify-end gap-1"><Link :href="route('inventory.kits.show',row.id)" class="size-8 grid place-items-center rounded-md hover:bg-accent" title="View"><Eye class="size-4"/></Link></div></template>
    </DataTable>
    </PageHeader>
  </AdminLayout>
</template>
