<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { FileDown, Wallet, Printer } from 'lucide-vue-next';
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
const props = defineProps<{ receivables:any; filters:any }>();
const search = ref(props.filters?.search ?? '');
const status = ref(props.filters?.status ?? '');
function applyFilters() { router.get(route('accounts.receivables.index'), { search: search.value || undefined, status: status.value || undefined }); }
function clearFilters() { search.value = ''; status.value = ''; applyFilters(); }


const { downloadPdf } = useReportPdf();
const pdfPayload = computed(() => ({
    title: 'Receivables (AR)',
    subtitle: 'Outstanding customer invoices · BDT',
    permission: 'accounts.receivables.view',
    orientation: 'landscape',
    meta: {
        'Records': String(props.receivables.total ?? props.receivables.data.length),
        'Currency': 'BDT',
    },
    headings: ['Invoice No', 'Customer', 'Amount', 'Balance', 'Status', 'Due'],
    rows: props.receivables.data.map((r: any) => [r.invoice_no || r.journal?.journal_no, r.partner?.name ?? r.partner_id ?? '—', Number(r.amount) || 0, Number(r.amount) - Number(r.received_amount || 0), r.status, r.due_date]),
    footer: 'Receivables · Accounts',
}));
</script>
<template>
  <AdminLayout :breadcrumbs="[{title:'Accounts'},{title:'Receivables (AR)'}]">
    <Head title="Receivables" />
    <PageHeader title="Receivables (AR)" description="Customer invoices mirrored from receivables — unpaid RV/SV. Use Aging for buckets." :icon="Wallet" :actions="[{ label:'Download PDF', icon: FileDown, variant:'default', onClick: () => downloadPdf(pdfPayload) }, { label:'Print', icon: Printer, variant:'outline', onClick: () => printDocument() }]">
      <form @submit.prevent="applyFilters" class="flex flex-wrap items-end gap-3 rounded-xl border bg-card p-4" aria-label="Filter report">
        <label class="grid gap-1 text-sm">Search<input v-model="search" type="search" placeholder="Document, journal or partner" class="h-9 rounded-md border bg-background px-3" /></label>
        <label class="grid gap-1 text-sm">Status<select v-model="status" class="h-9 rounded-md border bg-background px-3"><option value="">All statuses</option><option value="open">Open</option><option value="partial">Partial</option><option value="paid">Paid</option><option value="overdue">Overdue</option><option value="void">Void</option></select></label>
        <button type="submit" class="h-9 rounded-md bg-primary px-4 text-sm text-primary-foreground">Apply filters</button>
        <button type="button" @click="clearFilters" class="h-9 rounded-md border px-4 text-sm">Clear</button>
      </form>
      <AcctSection title="Outstanding customer invoices" :description="`${receivables.total ?? receivables.data.length} record(s) · BDT`">
        <StaticTable flush>
            <thead class="bg-muted/40 text-xs uppercase tracking-widest"><tr><th class="px-3 py-2.5 text-left">Invoice No</th><th class="px-3 py-2.5 text-left">Customer</th><th class="px-3 py-2.5 text-right">Amount</th><th class="px-3 py-2.5 text-right">Balance</th><th class="px-3 py-2.5 text-center">Status</th><th class="px-3 py-2.5 text-left">Due</th></tr></thead>
            <tbody class="divide-y"><tr v-for="r in receivables.data" :key="r.id" class="hover:bg-muted/30"><td class="px-3 py-2.5 font-mono text-xs font-bold">{{ r.invoice_no || r.journal?.journal_no }}</td><td class="px-3 py-2.5">{{ r.partner?.name ?? r.partner_id ?? '—' }}</td><td class="px-3 py-2.5 text-right font-mono">{{ formatCurrency(Number(r.amount)) }}</td><td class="px-3 py-2.5 text-right font-mono font-bold">{{ formatCurrency(Number(r.amount)-Number(r.received_amount || 0)) }}</td><td class="px-3 py-2.5 text-center"><StatusBadge :label="r.status" :tone="r.status==='paid'?'success':r.status==='overdue'?'danger':'warning'" /></td><td class="px-3 py-2.5 text-xs">{{ formatDate(r.due_date) }}</td></tr><tr v-if="!receivables.data.length"><td colspan="6" class="px-3 py-6"><AcctEmpty title="No receivables" hint="Create an RV/SV journal with a customer partner — it appears here as outstanding." :icon="Wallet" /></td></tr></tbody>
          </StaticTable>
      </AcctSection>
      <nav v-if="receivables.last_page > 1" class="flex items-center justify-between gap-3 text-sm" aria-label="Report pages">
        <Link v-if="receivables.prev_page_url" :href="receivables.prev_page_url" class="rounded-md border px-3 py-2">Previous</Link><span v-else></span>
        <span>Page {{ receivables.current_page }} of {{ receivables.last_page }}</span>
        <Link v-if="receivables.next_page_url" :href="receivables.next_page_url" class="rounded-md border px-3 py-2">Next</Link><span v-else></span>
      </nav>
    </PageHeader>
  </AdminLayout>
</template>
