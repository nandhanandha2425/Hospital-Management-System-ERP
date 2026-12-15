<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head } from '@inertiajs/vue3';

const props = defineProps<{
    title: string;
    href: string;
    description: string;
}>();
</script>

<template>
    <Head :title="props.title" />

    <AppLayout :breadcrumbs="[{ title: props.title, href: props.href }]">
        <div class="p-4">
            <Heading :title="props.title" :description="props.description" />
            <slot>
                <p class="text-sm text-muted-foreground">This dashboard is a placeholder. The working screens arrive in a later phase.</p>
            </slot>
        </div>
    </AppLayout>
</template>
