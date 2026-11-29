<!-- Extra-duty desk: thin wrapper — the whole queue lives in the shared component. -->
<script setup lang="ts">
import OvertimeQueue from '@hrm/Components/OvertimeQueue.vue';
import type { Paginator } from '@core/types';

defineProps<{
  requests: Paginator<any>; queueRoute: string; canApprove: boolean; filterDefs: any[];
  totals: { days: number; employees: number; approved_hours: number; attendance_hours: number; source_hours: number };
  sheet: any;
}>();
</script>

<template>
  <OvertimeQueue
    kind="Extra Duty"
    :requests="requests"
    :queue-route="queueRoute"
    :can-approve="canApprove"
    :filter-defs="filterDefs"
    :totals="totals"
    :sheet="sheet"
  />
</template>
