<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';

interface Props {
    class?: string;
}

defineProps<Props>();
</script>

<template>
    <div class="flex aspect-square size-9 items-center justify-center rounded-sm border border-sidebar-primary/60 text-sidebar-primary">
        <AppLogoIcon class="size-4 fill-current" />
    </div>
    <div class="ml-1 grid flex-1 text-left leading-none">
        <span class="truncate font-display text-xl font-semibold tracking-wide">Hospital ERP</span>
        <span class="mt-1 truncate text-[0.625rem] font-medium uppercase tracking-[0.22em] text-sidebar-primary">Care management</span>
    </div>
</template>
