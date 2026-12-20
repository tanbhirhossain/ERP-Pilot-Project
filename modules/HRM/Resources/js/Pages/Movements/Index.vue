<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import PageHeader from '@core/Components/PageHeader.vue';
import DataTable, { type DataTableColumn } from '@core/Components/DataTable.vue';
import { ArrowLeftRight } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import type { FilterDef, Paginator } from '@core/types';

interface Row {
  id: number;
  movement_no: string;
  employee_id: string;
  employee?: { full_name?: string } | null;
  movement_type: string;
  effective_date?: string | null;
  from_department_id?: number | null;
  to_department_id?: number | null;
  from_designation_id?: number | null;
  to_designation_id?: number | null;
  from_department?: { name?: string } | null;
  to_department?: { name?: string } | null;
  from_designation?: { name?: string } | null;
  to_designation?: { name?: string } | null;
  increment_amount?: number | string;
  status: string;
}

defineProps<{ movements: Paginator<Row> }>();

const tone = (s: string) => ({ Draft: 'bg-slate-400 text-white', Pending: 'bg-amber-500 text-white', Approved: 'bg-emerald-500 text-white', Rejected: 'bg-red-500 text-white', Cancelled: 'bg-zinc-500 text-white' }[s] || 'bg-muted');

/*
 * SQA-OBS-MOVEMENTS: this register was a StaticTable - no search box, no sortable column at all.
 * With volume it was unmanageable. It is now the same DataTable the other registers use: the
 * query string carries search/sort/filters and the controller whitelists the sort key.
 */
const columns: DataTableColumn[] = [
  { key: 'movement_no', label: 'Movement', sortable: true },
  { key: 'employee_id', label: 'Employee', sortable: true },
  { key: 'movement_type', label: 'Type', align: 'center', sortable: true },
  { key: 'effective_date', label: 'Effective', align: 'center', sortable: true },
  { key: 'change', label: 'Change', align: 'center' },
  { key: 'status', label: 'Status', align: 'center', sortable: true },
];
const statusFilters: FilterDef[] = [
  { key: 'status', label: 'Status', kind: 'select', options: [
    { value: 'Draft', label: 'Draft' }, { value: 'Pending', label: 'Pending' }, { value: 'Approved', label: 'Approved' },
    { value: 'Rejected', label: 'Rejected' }, { value: 'Cancelled', label: 'Cancelled' },
  ] },
  { key: 'movement_type', label: 'Type', kind: 'select', options: [
    { value: 'Transfer', label: 'Transfer' }, { value: 'Promotion', label: 'Promotion' }, { value: 'Demotion', label: 'Demotion' },
    { value: 'Department Change', label: 'Department Change' }, { value: 'Designation Change', label: 'Designation Change' },
    { value: 'Grade Change', label: 'Grade Change' }, { value: 'Location Transfer', label: 'Location Transfer' },
  ] },
];
</script>
<template>
  <AdminLayout :breadcrumbs="[{ title: 'HRM' }, { title: 'Transfers & Promotions' }]">
    <Head title="Movements — HRM"/>
    <div class="mx-auto max-w-7xl space-y-6">
      <PageHeader title="Transfers / Promotions" description="Every department/designation/grade/salary change is a versioned movement (Draft→Pending→Approved). Approved auto-updates employee master + salary history + optional PAYROLL increment." :icon="ArrowLeftRight">
        <template #actions>
          <Link :href="route('hrm.movements.create')"><Button class="bg-primary">+ New Movement</Button></Link>
        </template>
      </PageHeader>

      <DataTable
        route-name="hrm.movements.index"
        title="Movements"
        :columns="columns"
        :rows="movements.data"
        :meta="movements.meta"
        :filter-defs="statusFilters"
        search-placeholder="Search movement no, employee or ID…"
        empty-title="No movements"
        empty-description="Transfers, promotions and grade changes all start here."
      >
        <template #cell-movement_no="{ row }">
          <Link :href="route('hrm.movements.show', (row as Row).id)" class="font-mono font-bold text-primary hover:underline">{{ (row as Row).movement_no }}</Link>
        </template>
        <template #cell-employee_id="{ row }">
          <div class="font-medium">{{ (row as Row).employee?.full_name || (row as Row).employee_id }}</div>
          <div class="font-mono text-xs text-muted-foreground">{{ (row as Row).employee_id }}</div>
        </template>
        <template #cell-movement_type="{ row }">
          <span class="rounded bg-muted px-2 py-1 text-xs font-medium">{{ (row as Row).movement_type }}</span>
        </template>
        <template #cell-effective_date="{ row }">
          <span class="text-xs">{{ (row as Row).effective_date?.slice(0, 10) }}</span>
        </template>
        <template #cell-change="{ row }">
          <span v-if="(row as Row).from_department_id !== (row as Row).to_department_id || (row as Row).from_designation_id !== (row as Row).to_designation_id" class="text-xs">
            {{ (row as Row).from_department?.name || (row as Row).from_designation?.name || '—' }} → {{ (row as Row).to_department?.name || (row as Row).to_designation?.name || '—' }}
          </span>
          <span v-else class="text-muted-foreground">—</span>
          <span v-if="Number((row as Row).increment_amount) > 0" class="ml-1 font-bold text-emerald-600">+{{ (row as Row).increment_amount }}</span>
        </template>
        <template #cell-status="{ row }">
          <span :class="['rounded-full px-2 py-1 text-xs font-medium', tone((row as Row).status)]">{{ (row as Row).status }}</span>
        </template>
      </DataTable>

      <p class="text-xs text-muted-foreground">Statuses: Draft (editable) → Pending (await HR/Management) → Approved (applied) / Rejected / Cancelled. On approve: employee <code>department_id/designation_id</code> updated + <code>employee_salaries</code> row added + <code>salary_increments</code> audit row for PAYROLL traceability.</p>
    </div>
  </AdminLayout>
</template>
