<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Check, Pencil, Plus, Tag, X } from 'lucide-vue-next';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import PageHeader from '@core/Components/PageHeader.vue';

interface LedgerAccountOption {
    id: number;
    code: string;
    name: string;
    account_type: string;
    nature: 'debit' | 'credit';
}

interface AssetCategoryRecord {
    id: number;
    name: string;
    code: string;
    asset_account_id: number;
    accum_dep_account_id: number;
    dep_expense_account_id: number;
    default_method: 'straight_line' | 'declining_balance';
    default_useful_life_years: number;
    default_salvage_pct: number | string;
    default_db_factor: number | string;
    is_active: boolean;
    notes?: string | null;
    asset_account?: Pick<LedgerAccountOption, 'id' | 'code' | 'name'> | null;
    accum_dep_account?: Pick<LedgerAccountOption, 'id' | 'code' | 'name'> | null;
    dep_expense_account?: Pick<LedgerAccountOption, 'id' | 'code' | 'name'> | null;
}

const props = defineProps<{
    categories: AssetCategoryRecord[];
    accounts: LedgerAccountOption[];
    canManage: boolean;
}>();

const assetCostAccounts = computed(() => props.accounts.filter((account) => account.account_type === 'asset' && account.nature === 'debit'));
const accumulatedDepAccounts = computed(() => props.accounts.filter((account) => account.account_type === 'asset' && account.nature === 'credit'));
const depreciationExpenseAccounts = computed(() => props.accounts.filter((account) => account.account_type === 'expense' && account.nature === 'debit'));
const formOpen = ref(false);
const editingId = ref<number | null>(null);

const form = useForm({
    name: '',
    code: '',
    asset_account_id: '' as number | string,
    accum_dep_account_id: '' as number | string,
    dep_expense_account_id: '' as number | string,
    default_method: 'straight_line' as 'straight_line' | 'declining_balance',
    default_useful_life_years: '5',
    default_salvage_pct: '0',
    default_db_factor: '2.00',
    is_active: true,
    notes: '',
});

const firstError = computed(() => Object.values(form.errors)[0] as string | undefined);
const canSubmit = computed(() => Boolean(
    form.name.trim() && form.code.trim() && form.asset_account_id && form.accum_dep_account_id
    && form.dep_expense_account_id && form.default_useful_life_years && form.default_salvage_pct !== ''
    && form.default_db_factor !== '' && assetCostAccounts.value.length && accumulatedDepAccounts.value.length
    && depreciationExpenseAccounts.value.length,
));

function beginCreate() {
    editingId.value = null;
    form.reset();
    form.clearErrors();
    form.is_active = true;
    formOpen.value = true;
}

function beginEdit(category: AssetCategoryRecord) {
    form.reset();
    form.clearErrors();
    editingId.value = category.id;
    form.name = category.name;
    form.code = category.code;
    form.asset_account_id = String(category.asset_account_id);
    form.accum_dep_account_id = String(category.accum_dep_account_id);
    form.dep_expense_account_id = String(category.dep_expense_account_id);
    form.default_method = category.default_method;
    form.default_useful_life_years = String(category.default_useful_life_years);
    form.default_salvage_pct = String(category.default_salvage_pct);
    form.default_db_factor = String(category.default_db_factor);
    form.is_active = category.is_active;
    form.notes = category.notes ?? '';
    formOpen.value = true;
}

function closeForm() {
    formOpen.value = false;
    editingId.value = null;
    form.reset();
    form.clearErrors();
}

function submit() {
    const options = {
        preserveScroll: true,
        onSuccess: () => closeForm(),
    };

    if (editingId.value) {
        form.put(route('accounts.assets.categories.update', editingId.value), options);
    } else {
        form.post(route('accounts.assets.categories.store'), options);
    }
}

function accountLabel(account?: Pick<LedgerAccountOption, 'code' | 'name'> | null) {
    return account ? `${account.code} · ${account.name}` : 'Mapped account unavailable';
}
</script>

<template>
  <AdminLayout :breadcrumbs="[{ title: 'Accounts' }, { title: 'Fixed Asset Categories' }]">
    <Head title="Fixed Asset Categories" />
    <PageHeader
      title="Fixed Asset Categories"
      description="Map each asset class to its ledger accounts and depreciation defaults. Categories are maintained here—no setup seeder is required."
      :icon="Tag"
      :stats="[
        { label: 'Categories', value: String(categories.length) },
        { label: 'Active', value: String(categories.filter((category) => category.is_active).length) },
        { label: 'Eligible asset accounts', value: String(assetCostAccounts.length) },
      ]"
    >
      <template #actions>
        <div class="flex items-center gap-2">
          <Link :href="route('accounts.assets.index')">
            <Button variant="outline" size="sm" class="rounded-full"><ArrowLeft class="size-4" /> Fixed assets</Button>
          </Link>
          <Button v-if="canManage" size="sm" class="rounded-full" @click="beginCreate"><Plus class="size-4" /> New category</Button>
        </div>
      </template>
    </PageHeader>

    <div v-if="!assetCostAccounts.length || !accumulatedDepAccounts.length || !depreciationExpenseAccounts.length" class="rounded-xl border border-amber-500/30 bg-amber-500/5 p-4 text-sm">
      <p class="font-medium">Posting accounts are needed before a category can be saved.</p>
      <p class="mt-1 text-muted-foreground">Create or activate a debit-balance asset account, a credit-balance asset account, and a debit-balance expense account in the Chart of Accounts. Group and inactive accounts cannot be mapped.</p>
    </div>

    <section v-if="formOpen && canManage" class="rounded-xl border bg-card p-5 shadow-sm">
      <div class="flex items-center justify-between gap-3">
        <div>
          <h2 class="flex items-center gap-2 font-semibold"><Tag class="size-4 text-primary" />{{ editingId ? 'Edit category' : 'New category' }}</h2>
          <p class="mt-1 text-xs text-muted-foreground">All three mappings must be distinct active posting accounts with the shown balance type.</p>
        </div>
        <Button variant="ghost" size="icon" class="size-8" type="button" aria-label="Close" @click="closeForm"><X class="size-4" /></Button>
      </div>

      <form class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="submit">
        <div>
          <Label for="asset-category-name">Category name</Label>
          <Input id="asset-category-name" v-model="form.name" maxlength="150" autocomplete="off" placeholder="e.g. IT Equipment" />
        </div>
        <div>
          <Label for="asset-category-code">Code</Label>
          <Input id="asset-category-code" v-model="form.code" maxlength="40" autocomplete="off" placeholder="e.g. IT" />
        </div>
        <div>
          <Label for="asset-category-method">Depreciation method</Label>
          <select id="asset-category-method" v-model="form.default_method" class="h-10 w-full rounded-md border bg-background px-3 text-sm">
            <option value="straight_line">Straight line</option>
            <option value="declining_balance">Declining balance</option>
          </select>
        </div>
        <div>
          <Label for="asset-category-life">Useful life (years)</Label>
          <Input id="asset-category-life" v-model="form.default_useful_life_years" type="number" min="1" max="100" step="1" />
        </div>
        <div>
          <Label for="asset-category-salvage">Salvage (% of cost)</Label>
          <Input id="asset-category-salvage" v-model="form.default_salvage_pct" type="number" min="0" max="100" step="0.01" />
        </div>
        <div>
          <Label for="asset-category-factor">Declining-balance factor</Label>
          <Input id="asset-category-factor" v-model="form.default_db_factor" type="number" min="0.01" max="10" step="0.01" />
        </div>
        <div>
          <Label for="asset-category-cost-account">Gross fixed-asset account · debit asset</Label>
          <select id="asset-category-cost-account" v-model="form.asset_account_id" class="h-10 w-full rounded-md border bg-background px-3 text-sm">
            <option value="">Select account</option>
            <option v-for="account in assetCostAccounts" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }}</option>
          </select>
        </div>
        <div>
          <Label for="asset-category-accum-account">Accumulated depreciation · credit asset</Label>
          <select id="asset-category-accum-account" v-model="form.accum_dep_account_id" class="h-10 w-full rounded-md border bg-background px-3 text-sm">
            <option value="">Select account</option>
            <option v-for="account in accumulatedDepAccounts" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }}</option>
          </select>
        </div>
        <div>
          <Label for="asset-category-expense-account">Depreciation expense · debit expense</Label>
          <select id="asset-category-expense-account" v-model="form.dep_expense_account_id" class="h-10 w-full rounded-md border bg-background px-3 text-sm">
            <option value="">Select account</option>
            <option v-for="account in depreciationExpenseAccounts" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }}</option>
          </select>
        </div>
        <div class="flex items-center gap-2 pt-5">
          <input id="asset-category-active" v-model="form.is_active" type="checkbox" class="size-4 rounded border-input accent-primary" />
          <Label for="asset-category-active" class="cursor-pointer">Active and available for new assets/bills</Label>
        </div>
        <div class="sm:col-span-2 xl:col-span-4">
          <Label for="asset-category-notes">Notes (optional)</Label>
          <textarea id="asset-category-notes" v-model="form.notes" rows="2" maxlength="1000" class="mt-1 w-full rounded-md border bg-background px-3 py-2 text-sm" placeholder="Purpose or policy notes"></textarea>
        </div>
        <div class="sm:col-span-2 xl:col-span-4 flex flex-wrap items-center justify-between gap-3">
          <p class="text-xs text-muted-foreground">Account mappings are validated again on the server; inactive, group, or wrong-balance accounts are rejected.</p>
          <div class="flex justify-end gap-2">
            <Button variant="outline" type="button" @click="closeForm">Cancel</Button>
            <Button :disabled="form.processing || !canSubmit"><Check class="size-4" />{{ editingId ? 'Save changes' : 'Create category' }}</Button>
          </div>
        </div>
      </form>
      <p v-if="firstError" class="mt-3 rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ firstError }}</p>
    </section>

    <div class="rounded-xl border bg-card shadow-sm">
      <div class="overflow-auto">
        <table class="w-full min-w-[980px] text-sm">
          <thead class="bg-muted/50 text-left text-xs text-muted-foreground">
            <tr>
              <th class="px-4 py-3">Category</th>
              <th class="px-4 py-3">Gross asset · Dr</th>
              <th class="px-4 py-3">Accumulated depreciation · Cr</th>
              <th class="px-4 py-3">Depreciation expense · Dr</th>
              <th class="px-4 py-3">Defaults</th>
              <th class="px-4 py-3">Status</th>
              <th v-if="canManage" class="px-4 py-3 text-right">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y">
            <tr v-for="category in categories" :key="category.id" class="hover:bg-accent/40">
              <td class="px-4 py-3">
                <span class="font-medium">{{ category.name }}</span>
                <span class="block font-mono text-xs text-muted-foreground">{{ category.code }}</span>
              </td>
              <td class="px-4 py-3 text-xs">{{ accountLabel(category.asset_account) }}</td>
              <td class="px-4 py-3 text-xs">{{ accountLabel(category.accum_dep_account) }}</td>
              <td class="px-4 py-3 text-xs">{{ accountLabel(category.dep_expense_account) }}</td>
              <td class="px-4 py-3 text-xs">
                <span class="capitalize">{{ category.default_method.replace('_', ' ') }}</span>
                <span class="block text-muted-foreground">{{ category.default_useful_life_years }} years · {{ category.default_salvage_pct }}% salvage · {{ category.default_db_factor }}× factor</span>
              </td>
              <td class="px-4 py-3">
                <span class="inline-flex rounded-full border px-2 py-0.5 text-xs font-medium" :class="category.is_active ? 'border-emerald-500/20 bg-emerald-500/10 text-emerald-700' : 'border-border bg-muted text-muted-foreground'">{{ category.is_active ? 'Active' : 'Inactive' }}</span>
              </td>
              <td v-if="canManage" class="px-4 py-3 text-right">
                <Button variant="outline" size="sm" class="rounded-full" @click="beginEdit(category)"><Pencil class="size-3.5" /> Edit</Button>
              </td>
            </tr>
            <tr v-if="!categories.length">
              <td :colspan="canManage ? 7 : 6" class="px-4 py-10 text-center text-muted-foreground">No asset categories yet. Create one here after the required posting accounts exist.</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </AdminLayout>
</template>
