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
    /** Small uppercase label above the title, e.g. the module name. */
    eyebrow?: string;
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
        <div class="mx-auto flex w-full max-w-[1400px] flex-1 flex-col gap-6 p-5 md:p-10">
            <header v-if="!customHeader" class="flex flex-wrap items-end justify-between gap-4">
                <div class="space-y-3">
                    <p v-if="eyebrow" class="eyebrow">{{ eyebrow }}</p>
                    <h1 class="font-display text-3xl font-semibold leading-tight md:text-4xl">{{ title }}</h1>
                    <span class="gold-rule" aria-hidden="true" />
                    <p v-if="description" class="max-w-2xl text-base text-muted-foreground">{{ description }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <slot name="actions" />
                </div>
            </header>
            <slot v-else name="header" />

            <div role="status" aria-live="polite" class="empty:hidden">
                <p
                    v-if="notice"
                    class="rounded-sm border border-l-2 border-[#B8CBDB] border-l-[#264F73] bg-[#E4ECF3] px-4 py-2.5 text-sm text-[#264F73] dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100"
                >
                    {{ notice }}
                </p>
            </div>

            <slot />
        </div>
    </AppLayout>
</template>
