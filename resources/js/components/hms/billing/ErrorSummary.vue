<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Server-side refusals for billing actions (state rules such as "only a draft can be changed",
 * "more than the balance due"). Field errors also show next to their field; this summary makes sure
 * state errors without a field on screen are announced too.
 */
const page = usePage();
const messages = computed(() => Object.values((page.props.errors ?? {}) as Record<string, string>));
</script>

<template>
    <div role="alert" class="empty:hidden">
        <ul
            v-if="messages.length"
            class="list-inside list-disc rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100"
        >
            <li v-for="(message, i) in messages" :key="i">{{ message }}</li>
        </ul>
    </div>
</template>
