<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import type { Bank } from '@accounts/types';
import type { SelectOption } from '@core/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import PageHeader from '@core/Components/PageHeader.vue';
import FormSection from '@core/Components/FormSection.vue';
import FormField from '@core/Components/FormField.vue';
import FormActions from '@core/Components/FormActions.vue';
import FormCheckbox from '@core/Components/FormCheckbox.vue';
import SearchableSelect from '@core/Components/SearchableSelect.vue';
import { useUnsavedGuard } from '@core/Composables/useUnsavedGuard';
const props=defineProps<{ bank:Bank; accountOptions:SelectOption[] }>();
const form=useForm({ name:props.bank.name, code:props.bank.code, bank_name:props.bank.bank_name, branch_name:props.bank.branch_name??'', account_no:props.bank.account_no, account_holder:props.bank.account_holder??'', swift_code:props.bank.swift_code??'', account_id:props.bank.account_id, currency:(props.bank as any).currency??'BDT', opening_balance:props.bank.opening_balance, is_default:(props.bank as any).is_default??false, is_active:props.bank.is_active, notes:(props.bank as any).notes??'' });
useUnsavedGuard(() => form.isDirty);
function submit(){ form.put(route('accounts.banks.update', props.bank.id)); }
</script>
<template>
  <AdminLayout :breadcrumbs="[{ title: 'Accounts' }, { title: 'Banks', href: route('accounts.banks.index') }, { title: bank.code }, { title: 'Edit' }]"><Head :title="`Edit ${bank.code}`"/><PageHeader :title="`Edit ${bank.code}`" description="Complete the form — required *" :icon="Package">
    <div class="max-w-4xl"><form @submit.prevent="submit" class="space-y-4">
        <p v-if="Object.keys(form.errors).length" class="rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ Object.values(form.errors)[0] }}</p>
        <FormSection title="Details" :cols="2">
<FormField label="Name" required>
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.name"/>
    </template>
</FormField><FormField label="Code">
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.code"/>
    </template>
</FormField><FormField label="Bank Name" required>
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.bank_name"/>
    </template>
</FormField><FormField label="Branch">
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.branch_name"/>
    </template>
</FormField><FormField label="Account No" required>
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.account_no"/>
    </template>
</FormField><FormField label="Holder">
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.account_holder"/>
    </template>
</FormField><FormField label="Swift">
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.swift_code"/>
    </template>
</FormField><FormField label="Linked COA" required>
    <template #default="{ id, invalid }">
        <SearchableSelect :id="id" v-model="form.account_id" :options="accountOptions" endpoint="/accounts/api/options/accounts" disabled/>
        <p class="text-sm text-muted-foreground">The linked ledger account cannot be changed here; contact accounting for a controlled migration.</p>
    </template>
</FormField><FormField label="Opening Balance">
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model.number="form.opening_balance" type="number" step="0.01" readonly/>
        <p class="text-sm text-muted-foreground">Opening balance is set at creation and cannot be edited here.</p>
    </template>
</FormField><FormField label="Currency">
    <template #default="{ id, invalid }">
        <Input :id="id" :aria-invalid="invalid" v-model="form.currency"/>
    </template>
</FormField><FormField label="Notes">
    <template #default="{ id, invalid }">
        <textarea :id="id" :aria-invalid="invalid" v-model="form.notes" class="w-full rounded-md border px-3 py-2" rows="3"/>
    </template>
</FormField><div class="flex gap-4"><FormCheckbox v-model="form.is_default" label="Default" /><FormCheckbox v-model="form.is_active" label="Active" /></div><FormActions submit-label="Update" :processing="form.processing" :dirty="form.isDirty" :cancel-href="route('accounts.banks.index')" />
        </FormSection>
</form></div>    </PageHeader>
  </AdminLayout>
</template>
