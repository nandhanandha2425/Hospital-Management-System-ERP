<script setup lang="ts">
import type { LucideIcon } from 'lucide-vue-next';

defineProps<{ icon?: LucideIcon; title: string }>();
</script>

<template>
    <div class="rounded-xl border border-dashed border-border bg-muted/40 px-5 py-8 text-center">
        <component :is="icon" v-if="icon" class="mx-auto mb-3 size-8 text-primary" aria-hidden="true" />
        <p class="text-base font-semibold">{{ title }}</p>
        <div class="mt-1 text-muted-foreground">
            <slot />
        </div>
    </div>
</template>
