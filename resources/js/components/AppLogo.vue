<script setup lang="ts">
// E2E BUG-004: end users saw the framework's own name ("Laravel Starter Kit") on auth and
// settings screens. Brand with the shared application name instead.
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Props {
    class?: string;
}

defineProps<Props>();

const page = usePage();
const appName = computed(() => (page.props as Record<string, unknown>).name ?? 'ERP Pilot');
</script>

<template>
    <div class="bg-sidebar-primary text-sidebar-primary-foreground flex aspect-square size-8 items-center justify-center rounded-md">
        <AppLogoIcon class="size-5 fill-current text-white dark:text-black" />
    </div>
    <div class="ml-1 grid flex-1 text-left text-sm">
        <span class="mb-0.5 truncate leading-none font-semibold">{{ appName }}</span>
    </div>
</template>
