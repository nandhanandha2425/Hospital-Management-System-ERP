<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { Link } from '@inertiajs/vue3';

defineProps<{
    title?: string;
    description?: string;
}>();
</script>

<template>
    <div class="flex min-h-svh flex-col items-center justify-center gap-8 bg-background p-6 md:p-10">
        <div class="flex flex-col items-center gap-3 text-center">
            <Link :href="route('home')" class="flex size-12 items-center justify-center rounded-sm border border-gold-soft text-gold">
                <AppLogoIcon class="size-5 fill-current" />
                <span class="sr-only">Hospital ERP</span>
            </Link>
            <p class="eyebrow">Hospital ERP</p>
        </div>

        <div class="relative w-full max-w-md">
            <div
                class="pointer-events-none absolute inset-0 -translate-x-3 -translate-y-3 rounded-sm border border-gold-soft/70"
                aria-hidden="true"
            />
            <div class="relative rounded-sm border border-border/80 bg-card p-8 shadow-lift md:p-10">
                <div class="mb-8 space-y-3">
                    <h1 class="font-display text-3xl font-semibold leading-tight">{{ title }}</h1>
                    <span class="gold-rule" aria-hidden="true" />
                    <p class="text-sm text-muted-foreground">{{ description }}</p>
                </div>
                <slot />
            </div>
        </div>
    </div>
</template>
