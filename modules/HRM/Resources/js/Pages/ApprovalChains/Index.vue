<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AdminLayout from '@core/Layouts/AdminLayout.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ArrowDown, ArrowUp, Plus, RotateCcw, Save, Trash2, TriangleAlert, Workflow } from 'lucide-vue-next';

interface ChainStep { stage_key: string; stage_label: string; resolver: string; role_name: string | null; }
interface Chain { key: string; name: string; is_active: boolean; steps: ChainStep[]; }

const props = defineProps<{
  chains: Chain[];
  availableChains: { key: string; name: string }[];
  stageKeys: string[];
  resolvers: string[];
  roleOptions: string[];
  roleHolders: Record<string, number>;
  pending: Record<string, number>;
  canManage: boolean;
}>();

const clone = (s: ChainStep[]): ChainStep[] => JSON.parse(JSON.stringify(s)) as ChainStep[];
const editors = ref(props.chains.map((c) => ({
  key: c.key,
  name: c.name,
  original: JSON.stringify(c.steps),
  form: useForm<{ steps: ChainStep[] }>({ steps: clone(c.steps) }),
})));

type Editor = (typeof editors.value)[number];

const dirty = (e: Editor): boolean => JSON.stringify(e.form.steps) !== e.original;

function move(e: Editor, i: number, d: number): void {
  const s = e.form.steps;
  const j = i + d;
  if (j < 0 || j >= s.length) return;
  const t = s[i];
  s[i] = s[j];
  s[j] = t;
}

function add(e: Editor): void {
  if (!props.canManage || e.form.steps.length >= 10) return;
  e.form.steps.push({
    stage_key: props.stageKeys[0] ?? '',
    stage_label: '',
    resolver: 'role',
    role_name: props.roleOptions[0] ?? null,
  });
}

function remove(e: Editor, i: number): void {
  if (!props.canManage || e.form.steps.length <= 1) return;
  e.form.steps.splice(i, 1);
}

function reset(e: Editor): void {
  const orig = props.chains.find((c) => c.key === e.key);
  if (!orig) return;
  e.form.steps = clone(orig.steps);
  e.form.clearErrors();
}

function save(e: Editor): void {
  e.form.put(route('hrm.approval-chains.update', e.key), { preserveScroll: true });
}

function onResolver(e: Editor, i: number): void {
  if (e.form.steps[i].resolver === 'supervisor') e.form.steps[i].role_name = null;
}

const holders = (role: string | null): number => (role ? (props.roleHolders[role] ?? 0) : 0);
const firstCreateStage = (): ChainStep => ({
  stage_key: props.stageKeys[0] ?? '',
  stage_label: '',
  resolver: props.resolvers[0] ?? 'supervisor',
  role_name: null,
});
const createForm = useForm<{ key: string; name: string; steps: ChainStep[] }>({
  key: props.availableChains[0]?.key ?? '',
  name: props.availableChains[0]?.name ?? '',
  steps: [firstCreateStage()],
});

function selectNewChain(key: string): void {
  const definition = props.availableChains.find((c) => c.key === key);
  if (!definition) return;
  createForm.key = definition.key;
  createForm.name = definition.name;
}

function addCreateStage(): void {
  if (createForm.steps.length >= 10) return;
  createForm.steps.push({
    stage_key: props.stageKeys.find((key) => key !== 'supervisor') ?? props.stageKeys[0] ?? '',
    stage_label: '',
    resolver: 'role',
    role_name: props.roleOptions[0] ?? null,
  });
}

function removeCreateStage(i: number): void {
  if (createForm.steps.length <= 1) return;
  createForm.steps.splice(i, 1);
}

function moveCreateStage(i: number, d: number): void {
  const j = i + d;
  if (j < 0 || j >= createForm.steps.length) return;
  const current = createForm.steps[i];
  createForm.steps[i] = createForm.steps[j];
  createForm.steps[j] = current;
}

function createChain(): void {
  createForm.post(route('hrm.approval-chains.store'), {
    preserveScroll: true,
    onSuccess: () => {
      const next = props.availableChains[0];
      if (!next) return;
      createForm.key = next.key;
      createForm.name = next.name;
      createForm.steps = [firstCreateStage()];
      createForm.clearErrors();
    },
  });
}

const selectCls = 'flex h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-50';
</script>

<template>
  <AdminLayout :breadcrumbs="[{ title: 'Leave' }, { title: 'Approval Chains' }]">
    <Head title="Approval Chains — HRM" />
    <div class="max-w-5xl mx-auto space-y-6">
      <div class="flex items-center justify-between flex-wrap gap-3">
        <div>
          <h1 class="text-2xl font-bold flex items-center gap-2"><Workflow class="size-6 text-primary" /> Approval Chains</h1>
          <p class="text-sm text-muted-foreground">Who decides what, in which order. Add, remove or reorder stages — desks follow immediately.</p>
        </div>
        <div class="flex gap-2 text-xs">
          <span class="px-3 py-1.5 rounded-full bg-muted font-medium">Leave pending: {{ pending.leave ?? 0 }}</span>
          <span class="px-3 py-1.5 rounded-full bg-muted font-medium">OT/ED pending: {{ pending.overtime ?? 0 }}</span>
        </div>
      </div>

      <section v-if="canManage && availableChains.length" class="bg-card border rounded-xl p-4 space-y-4">
        <div>
          <h2 class="font-semibold">Create an approval chain</h2>
          <p class="text-sm text-muted-foreground">Only supported HR workflows can be created. Configure at least one stage before saving.</p>
        </div>
        <div class="grid gap-3 md:grid-cols-2">
          <div class="space-y-1">
            <Label>Workflow</Label>
            <select v-model="createForm.key" :class="selectCls" @change="selectNewChain(createForm.key)">
              <option v-for="c in availableChains" :key="c.key" :value="c.key">{{ c.name }}</option>
            </select>
          </div>
          <div class="space-y-1">
            <Label>Chain name *</Label>
            <Input v-model="createForm.name" placeholder="e.g. Leave" />
          </div>
        </div>
        <div v-for="(s, i) in createForm.steps" :key="i" class="grid gap-3 md:grid-cols-[1fr_1fr_1fr_1fr_auto] items-end border-t pt-3">
          <div class="space-y-1">
            <Label>Stage label *</Label>
            <Input v-model="s.stage_label" placeholder="e.g. HR and Admin" />
          </div>
          <div class="space-y-1">
            <Label>Stage key</Label>
            <select v-model="s.stage_key" :class="selectCls">
              <option v-for="k in stageKeys" :key="k" :value="k">{{ k }}</option>
            </select>
          </div>
          <div class="space-y-1">
            <Label>Decided by</Label>
            <select v-model="s.resolver" :class="selectCls" @change="s.role_name = s.resolver === 'supervisor' ? null : (s.role_name ?? roleOptions[0] ?? null)">
              <option v-for="r in resolvers" :key="r" :value="r">{{ r === 'supervisor' ? "Applicant's supervisor" : 'Role holders' }}</option>
            </select>
          </div>
          <div class="space-y-1">
            <Label>Role {{ s.resolver === 'role' ? '*' : '' }}</Label>
            <select v-model="s.role_name" :disabled="s.resolver !== 'role'" :class="selectCls">
              <option :value="null">—</option>
              <option v-for="r in roleOptions" :key="r" :value="r">{{ r }} ({{ holders(r) }})</option>
            </select>
            <p v-if="s.resolver === 'role' && holders(s.role_name) === 0" class="text-xs text-amber-600">Nobody holds this role — unresolved stages fall back to the desk.</p>
          </div>
          <div class="flex gap-1">
            <Button variant="outline" size="icon" :disabled="i === 0" title="Move stage up" @click="moveCreateStage(i, -1)"><ArrowUp class="size-4" /></Button>
            <Button variant="outline" size="icon" :disabled="i === createForm.steps.length - 1" title="Move stage down" @click="moveCreateStage(i, 1)"><ArrowDown class="size-4" /></Button>
            <Button variant="outline" size="icon" :disabled="createForm.steps.length <= 1" title="Remove stage" @click="removeCreateStage(i)"><Trash2 class="size-4 text-destructive" /></Button>
          </div>
        </div>
        <div class="flex flex-wrap items-center gap-3">
          <Button variant="outline" size="sm" :disabled="createForm.steps.length >= 10" @click="addCreateStage"><Plus class="size-4 mr-1" /> Add stage (max 10)</Button>
          <span class="text-xs text-muted-foreground">{{ createForm.steps.length }} stage(s)</span>
        </div>
        <div v-if="Object.keys(createForm.errors).length" class="text-sm text-destructive space-y-1">
          <p v-for="(message, key) in createForm.errors" :key="key">{{ message }}</p>
        </div>
        <Button :disabled="createForm.processing || !createForm.name.trim()" @click="createChain">{{ createForm.processing ? 'Creating…' : 'Create chain' }}</Button>
      </section>

      <div v-for="e in editors" :key="e.key" class="bg-card border rounded-xl overflow-hidden">
        <div class="p-4 border-b flex items-center justify-between flex-wrap gap-2">
          <div>
            <h3 class="font-semibold">{{ e.name }}</h3>
            <p class="text-xs text-muted-foreground">{{ e.form.steps.length }} stage(s) · top decides first</p>
          </div>
          <div class="flex gap-2">
            <Button v-if="canManage" variant="outline" size="sm" :disabled="!dirty(e)" @click="reset(e)"><RotateCcw class="size-4 mr-1" /> Reset</Button>
            <Button v-if="canManage" size="sm" :disabled="!dirty(e) || e.form.processing" class="bg-emerald-600 hover:bg-emerald-700" @click="save(e)"><Save class="size-4 mr-1" /> {{ e.form.processing ? 'Saving…' : 'Save' }}</Button>
          </div>
        </div>

        <div class="divide-y">
          <div v-for="(s, i) in e.form.steps" :key="i" class="p-4 grid gap-3 md:grid-cols-[2rem_1fr_1fr_1fr_1fr_auto] items-end">
            <div class="flex md:flex-col items-center gap-1">
              <span class="size-8 rounded-full bg-primary text-primary-foreground text-sm font-bold flex items-center justify-center">{{ i + 1 }}</span>
            </div>
            <div class="space-y-1">
              <Label>Stage label *</Label>
              <Input v-model="s.stage_label" :disabled="!canManage" placeholder="e.g. HR and Admin" />
            </div>
            <div class="space-y-1">
              <Label>Stage key</Label>
              <select v-model="s.stage_key" :disabled="!canManage" :class="selectCls">
                <option v-for="k in stageKeys" :key="k" :value="k">{{ k }}</option>
              </select>
            </div>
            <div class="space-y-1">
              <Label>Decided by</Label>
              <select v-model="s.resolver" :disabled="!canManage" :class="selectCls" @change="onResolver(e, i)">
                <option v-for="r in resolvers" :key="r" :value="r">{{ r === 'supervisor' ? "Applicant's supervisor" : 'Role holders' }}</option>
              </select>
            </div>
            <div class="space-y-1">
              <Label>Role {{ s.resolver === 'role' ? '*' : '' }}</Label>
              <select v-model="s.role_name" :disabled="!canManage || s.resolver !== 'role'" :class="selectCls">
                <option :value="null">—</option>
                <option v-for="r in roleOptions" :key="r" :value="r">{{ r }} ({{ holders(r) }})</option>
              </select>
              <p v-if="s.resolver === 'role' && holders(s.role_name) === 0" class="text-xs text-amber-600 flex items-center gap-1">
                <TriangleAlert class="size-3" /> Nobody holds this role — rows fall back to the desk.
              </p>
            </div>
            <div v-if="canManage" class="flex gap-1">
              <Button variant="outline" size="icon" :disabled="i === 0" title="Move up" @click="move(e, i, -1)"><ArrowUp class="size-4" /></Button>
              <Button variant="outline" size="icon" :disabled="i === e.form.steps.length - 1" title="Move down" @click="move(e, i, 1)"><ArrowDown class="size-4" /></Button>
              <Button variant="outline" size="icon" :disabled="e.form.steps.length <= 1" title="Remove stage" @click="remove(e, i)"><Trash2 class="size-4 text-destructive" /></Button>
            </div>
          </div>
        </div>

        <div class="p-4 border-t bg-muted/30 flex items-center justify-between flex-wrap gap-2">
          <Button v-if="canManage" variant="outline" size="sm" :disabled="e.form.steps.length >= 10" @click="add(e)"><Plus class="size-4 mr-1" /> Add stage (max 10)</Button>
          <span v-else class="text-xs text-muted-foreground">Read-only — you lack the chain manage permission.</span>
          <div v-if="Object.keys(e.form.errors).length" class="text-xs text-destructive font-medium space-y-0.5">
            <p v-for="(msg, k) in e.form.errors" :key="k">{{ msg }}</p>
          </div>
        </div>
      </div>

      <div class="bg-card border rounded-xl p-4 text-xs text-muted-foreground space-y-1.5">
        <p><strong class="text-foreground">Positions decide in-flight requests.</strong> A request sitting at position 2 is decided by whoever the live chain names at position 2 — so removing a stage pulls waiting requests forward past it instead of stranding them.</p>
        <p><strong class="text-foreground">Empty stages never deadlock.</strong> An unmapped supervisor or a role nobody holds falls back to the desk permission holders, who see the row on their desk until the chain is fixed.</p>
      </div>
    </div>
  </AdminLayout>
</template>
