<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import type { Warehouse as WarehouseEntity } from '@inventory/types';
import { ref } from 'vue';
import { Warehouse, MapPin, Boxes, Plus, Pencil, Trash2 } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import PageHeader from '@core/Components/PageHeader.vue';
import StatusBadge from '@core/Components/StatusBadge.vue';
import { confirmDialog } from '@core/Composables/useConfirm';
const props = defineProps<{ warehouse:WarehouseEntity; stockSummary:any }>();
// SQA-072 — bins/shelves are managed inline on this card (there is no standalone page).
const locTypes = ['receiving', 'storage', 'packing', 'shipping', 'qc', 'return', 'other'];
const showLocForm = ref(false);
const editingLoc = ref<any>(null);
const locForm = useForm({ name: '', code: '', type: 'storage', aisle: '', rack: '', shelf: '', bin: '', is_active: true as boolean });
function openLocAdd(){ editingLoc.value = null; locForm.reset(); locForm.type = 'storage'; locForm.is_active = true; locForm.clearErrors(); showLocForm.value = true; }
function openLocEdit(loc:any){ editingLoc.value = loc; locForm.name = loc.name; locForm.code = loc.code; locForm.type = loc.type; locForm.aisle = loc.aisle ?? ''; locForm.rack = loc.rack ?? ''; locForm.shelf = loc.shelf ?? ''; locForm.bin = loc.bin ?? ''; locForm.is_active = !!loc.is_active; locForm.clearErrors(); showLocForm.value = true; }
function submitLoc(){
  if (editingLoc.value) locForm.put(route('inventory.warehouses.locations.update', editingLoc.value.id), { preserveScroll: true, onSuccess: () => { showLocForm.value = false; } });
  else locForm.post(route('inventory.warehouses.locations.store', props.warehouse.id), { preserveScroll: true, onSuccess: () => { showLocForm.value = false; } });
}
async function delLoc(loc:any){
  if (!await confirmDialog({ title: `Delete ${loc.code}?`, description: 'The bin is removed. Locations holding stock cannot be deleted.', confirmLabel: 'Delete', danger: true })) return;
  router.delete(route('inventory.warehouses.locations.destroy', loc.id), { preserveScroll: true });
}
</script>
<template>
  <AdminLayout :breadcrumbs="[{ title: 'Inventory' }, { title: 'Warehouses', href: route('inventory.warehouses.index') }, { title: props.warehouse.code }]">
    <Head :title="props.warehouse.code" />    <PageHeader :title="props.warehouse.name" :description="`${props.warehouse.address_line || ''} ${props.warehouse.city} ${props.warehouse.district}`" :icon="Warehouse">
      <template #badge>
        <span class="font-mono text-sm px-2 py-0.5 rounded bg-amber-500/10 text-amber-600">{{ props.warehouse.code }}</span> <StatusBadge :label="props.warehouse.type" tone="primary"/>
      </template>
      <template #actions>
        <Link :href="route('inventory.warehouses.edit', props.warehouse.id)"><Button variant="outline" size="sm">Edit</Button></Link>
      </template>

      <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mt-4">
          <div class="bg-muted/40 rounded-lg p-3 border"><p class="text-xs text-muted-foreground">Locations</p><p class="text-lg font-bold">{{ props.warehouse.locations?.length ?? 0 }}</p></div>
          <div class="bg-muted/40 rounded-lg p-3 border"><p class="text-xs text-muted-foreground">Stock Lines</p><p class="text-lg font-bold">{{ props.warehouse.stocks?.length ?? 0 }}</p></div>
          <div class="bg-muted/40 rounded-lg p-3 border"><p class="text-xs text-muted-foreground">Manager</p><p class="font-bold">{{ props.warehouse.manager?.name || '—' }}</p></div>
          <div class="bg-muted/40 rounded-lg p-3 border"><p class="text-xs text-muted-foreground">Status</p><StatusBadge :label="props.warehouse.is_active?'Active':'Inactive'" :tone="props.warehouse.is_active?'success':'neutral'" /></div>
        </div>

      <div class="bg-card border rounded-xl p-4">
        <div class="flex items-center justify-between mb-2">
          <h3 class="font-semibold flex items-center gap-2"><MapPin class="size-4"/> Locations — {{ props.warehouse.locations?.length ?? 0 }}</h3>
          <Button size="sm" variant="outline" @click="showLocForm ? showLocForm = false : openLocAdd()"><Plus class="size-4"/> {{ showLocForm ? 'Close' : 'Add location' }}</Button>
        </div>
        <form v-if="showLocForm" @submit.prevent="submitLoc" class="mb-3 grid gap-3 rounded-lg border bg-muted/20 p-3 md:grid-cols-4">
          <div><Label>Name</Label><Input v-model="locForm.name" placeholder="Bin A-01" class="h-8"/><p v-if="locForm.errors.name" class="text-xs text-destructive">{{ locForm.errors.name }}</p></div>
          <div><Label>Code</Label><Input v-model="locForm.code" placeholder="A-01" class="h-8"/><p v-if="locForm.errors.code" class="text-xs text-destructive">{{ locForm.errors.code }}</p></div>
          <div><Label>Type</Label><select v-model="locForm.type" class="h-8 w-full rounded-md border bg-background px-2 text-sm" aria-label="Location type"><option v-for="t in locTypes" :key="t" :value="t">{{ t }}</option></select><p v-if="locForm.errors.type" class="text-xs text-destructive">{{ locForm.errors.type }}</p></div>
          <div class="flex items-end gap-2 pb-1"><input id="loc-active" type="checkbox" v-model="locForm.is_active" class="size-4"/><Label for="loc-active">Active</Label></div>
          <div><Label>Aisle</Label><Input v-model="locForm.aisle" class="h-8"/></div>
          <div><Label>Rack</Label><Input v-model="locForm.rack" class="h-8"/></div>
          <div><Label>Shelf</Label><Input v-model="locForm.shelf" class="h-8"/></div>
          <div><Label>Bin</Label><Input v-model="locForm.bin" class="h-8"/></div>
          <div class="md:col-span-4 flex gap-2"><Button size="sm" :disabled="locForm.processing">{{ editingLoc ? 'Save changes' : 'Add location' }}</Button><Button size="sm" variant="ghost" type="button" @click="showLocForm = false">Cancel</Button></div>
        </form>
        <div v-if="!props.warehouse.locations?.length && !showLocForm" class="text-sm text-muted-foreground py-4 text-center">No locations — add bins/shelves.</div>
        <div v-for="loc in props.warehouse.locations" :key="loc.id" class="border rounded p-2 text-sm flex items-center justify-between gap-2">
          <span>{{ loc.name }} ({{ loc.code }}) — {{ loc.type }}<span v-if="loc.aisle || loc.rack || loc.shelf || loc.bin" class="text-muted-foreground"> · {{ [loc.aisle, loc.rack, loc.shelf, loc.bin].filter(Boolean).join('/') }}</span></span>
          <span class="flex items-center gap-1">
            <span class="text-muted-foreground mr-1">{{ loc.is_active?'Active':'Inactive' }}</span>
            <button @click="openLocEdit(loc)" class="size-8 grid place-items-center rounded-md hover:bg-accent" title="Edit"><Pencil class="size-4"/></button>
            <button @click="delLoc(loc)" class="size-8 grid place-items-center rounded-md hover:bg-destructive/10 hover:text-destructive" title="Delete"><Trash2 class="size-4"/></button>
          </span>
        </div>
      </div>
      <div class="bg-card border rounded-xl p-4">
        <h3 class="font-semibold flex items-center gap-2 mb-2"><Boxes class="size-4"/> Stock Summary</h3>
        <div v-if="!props.warehouse.stocks?.length" class="text-sm text-muted-foreground py-4 text-center">No stock.</div>
        <div v-for="s in props.warehouse.stocks" :key="s.id" class="flex justify-between text-sm border-b py-1"><span>{{ s.product?.name || 'Product #'+s.product_id }}</span><span class="font-mono">{{ s.qty_on_hand }} @ {{ s.avg_cost }}</span></div>
      </div>
    </PageHeader>
  </AdminLayout>
</template>
