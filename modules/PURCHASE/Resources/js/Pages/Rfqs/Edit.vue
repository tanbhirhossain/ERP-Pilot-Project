<script setup lang="ts">
/**
 * Edit a draft quote round's lines (SQA-050).
 *
 * A draft round's question is still open: subject, due date, notes and lines can all change.
 * The requisition link is deliberately NOT editable here — re-pointing it would orphan the
 * lines' requisition_item_id write-back that the award relies on.
 */
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Handshake, Plus, Trash2, AlertCircle } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import SearchableSelect from '@core/Components/SearchableSelect.vue';
import PageHeader from '@core/Components/PageHeader.vue';
import FormField from '@core/Components/FormField.vue';
import FormSection from '@core/Components/FormSection.vue';
import FormActions from '@core/Components/FormActions.vue';
import AdminLayout from '@core/Layouts/AdminLayout.vue';

const props = defineProps<{
    rfq: Record<string, any>;
}>();

const blankLine = () => ({ requisition_item_id: null as number | null, description: '', qty: 1, uom_id: null as number | string | null });

const form = useForm({
    subject: props.rfq.subject ?? '',
    due_on: props.rfq.due_on ? String(props.rfq.due_on).slice(0, 10) : '',
    notes: props.rfq.notes ?? '',
    lines: (props.rfq.lines?.length ? props.rfq.lines : [{}]).map((l: any) => ({
        requisition_item_id: l.requisition_item_id ?? null,
        description: l.description ?? '',
        qty: Number(l.qty ?? 1),
        uom_id: l.uom_id ?? null,
    })),
});

function addLine() {
    if (form.lines.length < 100) {
        form.lines.push(blankLine());
    }
}

function dropLine(i: number) {
    if (form.lines.length > 1) {
        form.lines.splice(i, 1);
    }
}

const quoted = computed(() => form.lines.filter((l: any) => String(l.description).trim() !== '').length);
const errorCount = computed(() => Object.keys(form.errors).length);

function submit() {
    form.transform((data: any) => ({
        ...data,
        lines: data.lines.filter((l: any) => String(l.description).trim() !== ''),
    })).put(route('purchase.rfqs.update', props.rfq.id), { preserveScroll: true });
}
</script>

<template>
    <AdminLayout :breadcrumbs="[{ title: 'Purchase' }, { title: 'Quote Rounds', href: route('purchase.rfqs.index') }, { title: rfq.rfq_no, href: route('purchase.rfqs.show', rfq.id) }, { title: 'Edit' }]">
        <Head :title="`Edit ${rfq.rfq_no}`" />
        <div class="space-y-5">
            <PageHeader
                :title="`Edit ${rfq.rfq_no}`"
                description="Correct the question while it is still a draft. Once sent, the lines stop being editable."
                :icon="Handshake"
                :actions="[{ label: 'Back to round', href: route('purchase.rfqs.show', rfq.id), variant: 'outline' }]"
            />

            <form class="space-y-5" @submit.prevent="submit">
                <div v-if="errorCount" role="alert" class="flex items-start gap-3 rounded-xl border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">
                    <AlertCircle class="mt-0.5 size-4 shrink-0" />
                    <div>
                        <p class="font-semibold">{{ errorCount }} {{ errorCount === 1 ? 'field needs' : 'fields need' }} attention</p>
                        <p class="mt-0.5 text-destructive/85">{{ Object.values(form.errors)[0] as string }}</p>
                    </div>
                </div>

                <FormSection title="The ask" description="A subject vendors will still recognise in a month." :icon="Handshake" :cols="4">
                    <FormField label="Subject" required span="2" :error="form.errors.subject as string">
                        <template #default="{ id, invalid }">
                            <Input v-model="form.subject" :id="id" :aria-invalid="invalid" maxlength="180" placeholder="40 pallet racking bays, installed" />
                        </template>
                    </FormField>

                    <FormField label="Quotes due by" help="A soft date: it is shown on the round and on every expiry warning." :error="form.errors.due_on as string">
                        <template #default="{ id }">
                            <Input v-model="form.due_on" :id="id" type="date" class="font-mono" />
                        </template>
                    </FormField>

                    <FormField label="Notes to vendors" span="full" :error="form.errors.notes as string">
                        <template #default="{ id }">
                            <Textarea v-model="form.notes" :id="id" rows="2" class="resize-none" placeholder="Delivery within 21 days, prices in BDT, installation included." />
                        </template>
                    </FormField>
                </FormSection>

                <FormSection
                    title="Lines to price"
                    description="Describe what you need; a product may be named on the quote itself, not here."
                    plain
                    :badge="`${form.lines.length} line${form.lines.length === 1 ? '' : 's'}`"
                >
                    <template #actions>
                        <Button type="button" variant="outline" size="sm" :disabled="form.lines.length >= 100" @click="addLine">
                            <Plus class="size-4" /> Add line
                        </Button>
                    </template>

                    <div class="space-y-3">
                        <div class="hidden gap-x-5 xl:grid xl:grid-cols-12 xl:px-1">
                            <p class="col-span-7 text-xs font-semibold uppercase tracking-wider text-muted-foreground">What to price</p>
                            <p class="col-span-2 text-right text-xs font-semibold uppercase tracking-wider text-muted-foreground">Qty</p>
                            <p class="col-span-2 text-xs font-semibold uppercase tracking-wider text-muted-foreground">Unit</p>
                            <p class="text-xs" />
                        </div>

                        <div
                            v-for="(ln, i) in form.lines"
                            :key="i"
                            class="grid items-end gap-x-5 gap-y-3 rounded-xl border bg-card p-4 xl:grid-cols-12"
                            :class="form.errors[`lines.${i}.description`] ? 'border-destructive/50' : 'border-border'"
                        >
                            <FormField label="What to price" required class="xl:col-span-7" :label-class="'xl:sr-only'" :error="form.errors[`lines.${i}.description`] as string">
                                <template #default="{ id, invalid }">
                                    <Input v-model="ln.description" :id="id" :aria-invalid="invalid" maxlength="180" placeholder="Selective pallet racking, 4 tiers" />
                                </template>
                            </FormField>

                            <FormField label="Qty" required class="xl:col-span-2" :label-class="'xl:sr-only'" :error="form.errors[`lines.${i}.qty`] as string">
                                <template #default="{ id }">
                                    <Input v-model="ln.qty" :id="id" type="number" step="0.001" min="0.001" class="text-right font-mono" />
                                </template>
                            </FormField>

                            <FormField label="Unit" class="xl:col-span-2" :label-class="'xl:sr-only'" :error="form.errors[`lines.${i}.uom_id`] as string">
                                <SearchableSelect v-model="ln.uom_id" endpoint="/inventory/api/options/uoms" placeholder="pcs / set / m" />
                            </FormField>

                            <div class="flex justify-end xl:col-span-1">
                                <Button type="button" variant="ghost" size="icon" class="size-8 text-muted-foreground hover:text-destructive" :aria-label="`Remove line ${i + 1}`" @click="dropLine(i)">
                                    <Trash2 class="size-4" />
                                </Button>
                            </div>
                        </div>
                    </div>
                </FormSection>

                <FormActions submit-label="Save changes" :cancel-href="route('purchase.rfqs.show', rfq.id)" :processing="form.processing">
                    <template #summary>
                        <p class="text-xs text-muted-foreground">
                            {{ quoted }} of {{ form.lines.length }} line(s) filled · a draft round can still be edited; sending it to vendors cannot be undone.
                        </p>
                    </template>
                </FormActions>
            </form>
        </div>
    </AdminLayout>
</template>
