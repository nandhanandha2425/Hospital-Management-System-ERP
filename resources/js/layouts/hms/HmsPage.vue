<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import type { BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Shared frame for the HMS screens: static page title (never patient data), breadcrumbs,
 * header with actions, and a polite live region for status notices.
 */
const props = defineProps<{
    title: string;
    description?: string;
    breadcrumbs?: BreadcrumbItem[];
    notice?: string | null;
    /** Hide the default <h1> header when a page provides its own (it must still render an <h1>). */
    customHeader?: boolean;
}>();

const crumbs = computed<BreadcrumbItem[]>(() => (props.breadcrumbs?.length ? props.breadcrumbs : [{ title: props.title, href: '#' }]));
</script>

<template>
    <Head :title="title" />

    <AppLayout :breadcrumbs="crumbs">
        <div class="flex flex-1 flex-col gap-4 p-4 md:p-6">
            <header v-if="!customHeader" class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 class="text-xl font-semibold tracking-tight md:text-2xl">{{ title }}</h1>
                    <p v-if="description" class="text-sm text-muted-foreground">{{ description }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <slot name="actions" />
                </div>
            </header>
            <slot v-else name="header" />

            <div role="status" aria-live="polite" class="empty:hidden">
                <p
                    v-if="notice"
                    class="rounded-md border border-sky-300 bg-sky-50 px-3 py-2 text-sm text-sky-900 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100"
                >
                    {{ notice }}
                </p>
            </div>

            <slot />
        </div>
    </AppLayout>
</template>
