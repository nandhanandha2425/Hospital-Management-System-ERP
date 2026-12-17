<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

defineProps<{
    label: string;
    value: number | string;
    /** Optional destination: turns the card into a link. */
    href?: string;
    /** "warn" draws attention to something that needs action. */
    tone?: 'default' | 'warn';
    hint?: string;
}>();
</script>

<template>
    <component
        :is="href ? Link : 'div'"
        :href="href"
        class="block rounded-lg border bg-card p-4 text-card-foreground"
        :class="[
            href ? 'transition-colors hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring' : '',
            tone === 'warn' ? 'border-amber-500/50' : '',
        ]"
    >
        <p class="text-sm text-muted-foreground">{{ label }}</p>
        <p class="mt-1 text-3xl font-semibold tabular-nums" :class="tone === 'warn' && Number(value) > 0 ? 'text-amber-600 dark:text-amber-400' : ''">
            {{ value }}
        </p>
        <p v-if="hint" class="mt-1 text-xs text-muted-foreground">{{ hint }}</p>
    </component>
</template>
