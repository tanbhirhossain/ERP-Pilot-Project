<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { FileDown, CreditCard, Printer } from 'lucide-vue-next';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import { printDocument } from '@core/Composables/usePrint';
import { useReportPdf } from '@core/Composables/useReportPdf';
import PageHeader from '@core/Components/PageHeader.vue';
import StatusBadge from '@core/Components/StatusBadge.vue';
import AcctSection from '../../Components/AcctSection.vue';
import AcctEmpty from '../../Components/AcctEmpty.vue';
import { formatCurrency, formatDate } from '@core/Utils/format';
import { computed, ref } from 'vue';
import StaticTable from '@core/Components/StaticTable.vue';
const props = defineProps<{ payables:any; filters:any }>();
const search = ref(props.filters?.search ?? '');
const status = ref(props.filters?.status ?? '');
function applyFilters() { router.get(route('accounts.payables.index'), { search: search.value || undefined, status: status.value || undefined }); }
function clearFilters() { search.value = ''; status.value = ''; applyFilters(); }


const { downloadPdf } = useReportPdf();
const pdfPayload = computed(() => ({
    title: 'Payables (AP)',
    subtitle: 'Outstanding vendor bills · BDT',
    permission: 'accounts.payables.view',
    orientation: 'landscape',
    meta: {
        'Records': String(props.payables.total ?? props.payables.data.length),
        'Currency': 'BDT',
    },
    headings: ['Bill No', 'Vendor', 'Amount', 'Balance', 'Status', 'Due'],
    rows: props.payables.data.map((p: any) => [p.bill_no || p.journal?.journal_no, p.partner?.name ?? p.partner_id ?? '—', Number(p.amount) || 0, Number(p.amount) - Number(p.paid_amount || 0), p.status, p.due_date]),
    footer: 'Payables · Accounts',
}));
</script>
<template>
  <AdminLayout :breadcrumbs="[{title:'Accounts'},{title:'Payables (AP)'}]">
    <Head title="Payables" />
    <PageHeader title="Payables (AP)" description="Vendor bills mirrored from payables table — unpaid PV/vendor bills. Use Aging for buckets." :icon="CreditCard" :actions="[{ label:'Download PDF', icon: FileDown, variant:'default', onClick: () => downloadPdf(pdfPayload) }, { label:'Print', icon: Printer, variant:'outline', onClick: () => printDocument() }]">
      <form @submit.prevent="applyFilters" class="flex flex-wrap items-end gap-3 rounded-xl border bg-card p-4" aria-label="Filter report">
        <label class="grid gap-1 text-sm">Search<input v-model="search" type="search" placeholder="Document, journal or partner" class="h-9 rounded-md border bg-background px-3" /></label>
        <label class="grid gap-1 text-sm">Status<select v-model="status" class="h-9 rounded-md border bg-background px-3"><option value="">All statuses</option><option value="open">Open</option><option value="partial">Partial</option><option value="paid">Paid</option><option value="overdue">Overdue</option><option value="void">Void</option></select></label>
        <button type="submit" class="h-9 rounded-md bg-primary px-4 text-sm text-primary-foreground">Apply filters</button>
        <button type="button" @click="clearFilters" class="h-9 rounded-md border px-4 text-sm">Clear</button>
      </form>
      <AcctSection title="Outstanding vendor bills" :description="`${payables.total ?? payables.data.length} record(s) · BDT`">
        <StaticTable flush>
            <thead class="bg-muted/40 text-xs uppercase tracking-widest"><tr><th class="px-3 py-2.5 text-left">Bill No</th><th class="px-3 py-2.5 text-left">Vendor</th><th class="px-3 py-2.5 text-right">Amount</th><th class="px-3 py-2.5 text-right">Balance</th><th class="px-3 py-2.5 text-center">Status</th><th class="px-3 py-2.5 text-left">Due</th></tr></thead>
            <tbody class="divide-y"><tr v-for="p in payables.data" :key="p.id" class="hover:bg-muted/30"><td class="px-3 py-2.5 font-mono text-xs font-bold">{{ p.bill_no || p.journal?.journal_no }}</td><td class="px-3 py-2.5">{{ p.partner?.name ?? p.partner_id ?? '—' }}</td><td class="px-3 py-2.5 text-right font-mono">{{ formatCurrency(Number(p.amount)) }}</td><td class="px-3 py-2.5 text-right font-mono font-bold">{{ formatCurrency(Number(p.amount)-Number(p.paid_amount || 0)) }}</td><td class="px-3 py-2.5 text-center"><StatusBadge :label="p.status" :tone="p.status==='paid'?'success':p.status==='overdue'?'danger':'warning'" /></td><td class="px-3 py-2.5 text-xs">{{ formatDate(p.due_date) }}</td></tr><tr v-if="!payables.data.length"><td colspan="6" class="px-3 py-6"><AcctEmpty title="No payables" hint="Create a PV journal with a vendor partner — amount lands here as outstanding." :icon="CreditCard" /></td></tr></tbody>
          </StaticTable>
      </AcctSection>
      <nav v-if="payables.last_page > 1" class="flex items-center justify-between gap-3 text-sm" aria-label="Report pages">
        <Link v-if="payables.prev_page_url" :href="payables.prev_page_url" class="rounded-md border px-3 py-2">Previous</Link><span v-else></span>
        <span>Page {{ payables.current_page }} of {{ payables.last_page }}</span>
        <Link v-if="payables.next_page_url" :href="payables.next_page_url" class="rounded-md border px-3 py-2">Next</Link><span v-else></span>
      </nav>
    </PageHeader>
  </AdminLayout>
</template>
