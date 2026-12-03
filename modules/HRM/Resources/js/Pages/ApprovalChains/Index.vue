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
