<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Plus, Trash2 } from 'lucide-vue-next';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import FormSection from '@core/Components/FormSection.vue';
import FormField from '@core/Components/FormField.vue';
import FormActions from '@core/Components/FormActions.vue';
import SearchableSelect from '@core/Components/SearchableSelect.vue';
import { computed, ref } from 'vue';
import { useUnsavedGuard } from '@core/Composables/useUnsavedGuard';
const props = defineProps<{ order?: any }>();
const initItems = props.order?.items?.map((it:any)=>({ product_id: it.product_id, order_item_id: it.id, qty: Number(it.qty) - Number(it.qty_received||0), unit_price: Number(it.unit_price), discount_pct: Number(it.discount_pct||0), vat_rate: Number(it.vat_rate||0) })).filter((it:any)=>it.qty>0) ?? [{ product_id: null as number|null, order_item_id: null as number|null, qty: 1, unit_price: null as number|null, discount_pct: 0, vat_rate: 0 }];
const form = useForm({
  order_id: props.order?.id ?? null as number|null,
  vendor_id: props.order?.vendor_id ?? null as number|null,
  warehouse_id: props.order?.warehouse_id ?? null as number|null,
  receipt_date: new Date().toISOString().slice(0,10),
  notes: props.order ? `GRN for ${props.order.order_no}` : '',
  items: initItems,
});
useUnsavedGuard(() => form.isDirty);
const total = computed(()=> form.items.reduce((s,i)=>{ const g=(Number(i.qty)||0)*(Number(i.unit_price)||0); return s+g*(1-(Number(i.discount_pct)||0)/100)*(1+(Number(i.vat_rate)||0)/100); },0));
function addItem(){ form.items.push({ product_id: null, order_item_id: null, qty: 1, unit_price: null, discount_pct: 0, vat_rate: 0 }); }
function removeItem(i:number){ form.items.splice(i,1); if(!form.items.length) addItem(); }
function submit(){ form.post(route('purchase.receipts.store')); }
// E2E BUG-013/OBS-006: the linked flow used to start only from the PO side, so standalone GRNs
// never carried order_id and received qtys never moved. Picking an order reloads prefilled.
const linkOrderId = ref<number | null>(null);
function linkOrder(id: number | null){ if (id) router.get(route('purchase.receipts.create', { order_id: id })); }
</script>
<template>
  <AdminLayout :breadcrumbs="[{ title: 'Purchase' }, { title: 'Goods Receipts (GRN)', href: route('purchase.receipts.index') }, { title: 'New GRN' }]">
    <Head title="New GRN" />
    <div class="space-y-4">
      <h1 class="text-xl font-bold">New Goods Receipt (GRN) <span v-if="order" class="text-sm text-muted-foreground">for {{ order.order_no }}</span></h1>
      <p class="text-sm text-muted-foreground">Save this receipt as a draft, then confirm it on the next screen to post stock IN and the GRNI accrual.</p>
      <FormSection v-if="!order" title="Link purchase order" description="Receiving against an order? Attach it so lines, vendor and warehouse prefill and received quantities track." :cols="2" class="overflow-visible">
        <FormField label="Purchase order" span="2">
          <template #default="{ id }">
            <SearchableSelect :id="id" v-model="linkOrderId" endpoint="/purchase/api/options/orders" placeholder="Search purchase orders…" @update:model-value="(v) => linkOrder(v as number | null)"/>
          </template>
        </FormField>
      </FormSection>
      <form @submit.prevent="submit" class="space-y-4">
        <p v-if="Object.keys(form.errors).length" class="rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ Object.values(form.errors)[0] as string }}</p>
        <FormSection title="Details" :cols="2" class="overflow-visible">

        <div class="bg-card border rounded-xl p-4 space-y-4 col-span-full">
          <div class="grid grid-cols-1 sm:grid-cols-3 2xl:grid-cols-4 gap-4">
            <FormField label="Vendor" required>
    <template #default="{ id, invalid }">
        <SearchableSelect :id="id" v-model="form.vendor_id" endpoint="/partner/api/options/vendors" placeholder="Search vendor"/>
    </template>
</FormField>
            <FormField label="Warehouse" required>
    <template #default="{ id, invalid }">
        <SearchableSelect :id="id" v-model="form.warehouse_id" endpoint="/inventory/api/options/warehouses" placeholder="Receiving WH"/>
    </template>
</FormField>
            <FormField label="Receipt Date" required>
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.receipt_date" type="date"/>
    </template>
</FormField>
          </div>
          <FormField label="Notes">
    <template #default="{ id, invalid }">
        <Textarea :id="id" :aria-invalid="invalid" v-model="form.notes" rows="2"/>
    </template>
</FormField>
        </div>
        <div class="bg-card border rounded-xl p-4 space-y-3 col-span-full">
          <h3 class="font-semibold text-sm">Items — {{ total.toFixed(2) }} BDT</h3>
          <div v-for="(it,i) in form.items" :key="i" class="border rounded-lg p-3 space-y-3 relative bg-muted/10">
            <Button type="button" variant="ghost" size="icon" class="absolute top-2 right-2 size-6" @click="removeItem(i)"><Trash2 class="size-3"/></Button>
            <div class="grid grid-cols-1 sm:grid-cols-5 gap-3">
              <div class="space-y-1 sm:col-span-2"><Label>Product *</Label><SearchableSelect v-model="it.product_id" endpoint="/inventory/api/options/products" placeholder="Search SKU/barcode"/></div>
              <div class="space-y-1"><Label>Qty *</Label><Input v-model.number="it.qty" type="number" step="0.01"/></div>
              <div class="space-y-1"><Label>Price *</Label><Input v-model.number="it.unit_price" type="number" step="0.01"/></div>
              <div class="space-y-1"><Label>VAT%</Label><Input v-model.number="it.vat_rate" type="number" step="0.01"/></div>
            </div>
          </div>
          <Button type="button" variant="outline" size="sm" @click="addItem"><Plus class="size-4"/> Add Item</Button>
        </div>
        <FormActions :submit-label="`Save GRN draft — ${total.toFixed(2)} BDT`" :processing="form.processing" :dirty="form.isDirty" :cancel-href="route('purchase.receipts.index')" />
          </FormSection>
    </form>
    </div>
  </AdminLayout>
</template>
