<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import type { Uom } from '@inventory/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import PageHeader from '@core/Components/PageHeader.vue';
import FormSection from '@core/Components/FormSection.vue';
import FormField from '@core/Components/FormField.vue';
import FormSelect from '@core/Components/FormSelect.vue';
import FormActions from '@core/Components/FormActions.vue';
import FormCheckbox from '@core/Components/FormCheckbox.vue';
import { useUnsavedGuard } from '@core/Composables/useUnsavedGuard';
const props=defineProps<{ uom:Uom; uomOptions: { value: number; label: string }[] }>();
const form=useForm({ name:props.uom.name, symbol:props.uom.symbol, code:props.uom.code ?? '', base_uom_id:props.uom.base_uom_id ?? '', conversion_factor:props.uom.conversion_factor ?? '', is_active:props.uom.is_active });
useUnsavedGuard(() => form.isDirty);
function submit(){ form.put(route('inventory.uoms.update', props.uom.id)); }
</script>
<template>
  <AdminLayout :breadcrumbs="[{ title: 'Inventory' }, { title: 'UOMs', href: route('inventory.uoms.index') }, { title: uom.name }, { title: 'Edit' }]"><Head :title="`Edit ${uom.name}`"/><PageHeader :title="`Edit ${uom.name}`" description="Complete the form — required *" :icon="Package">
    <div class="max-w-4xl"><form @submit.prevent="submit" class="space-y-4"><p v-if="Object.keys(form.errors).length" class="rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ Object.values(form.errors)[0] }}</p>
        <FormSection title="Details" :cols="2">
<FormField label="Name" required>
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.name"/>
    </template>
</FormField><div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4"><FormField label="Symbol" required>
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.symbol"/>
    </template>
</FormField><FormField label="Code" required>
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.code" maxlength="20"/>
    </template>
</FormField></div><FormField label="Base UOM (leave empty for a base unit)">
    <template #default="{ id, invalid }">
        <FormSelect :id="id" :invalid="invalid" v-model="form.base_uom_id"><option value="">— Base unit —</option><option v-for="o in uomOptions" :key="o.value" :value="o.value">{{ o.label }}</option></FormSelect>
    </template>
</FormField><FormField label="Conversion factor (this unit = factor × base)">
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.conversion_factor" type="number" min="0.0001" step="0.0001"/>
    </template>
</FormField><FormCheckbox v-model="form.is_active" label="Active" /><FormActions submit-label="Update" :processing="form.processing" :dirty="form.isDirty" :cancel-href="route('inventory.uoms.index')" />
        </FormSection>
</form></div>    </PageHeader>
  </AdminLayout>
</template>
