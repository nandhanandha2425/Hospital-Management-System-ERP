<script setup lang="ts">
import Notice from '@/components/patient/Notice.vue';
import type { PortalLink, PortalPageProps } from '@/types/patient';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/** Tells the patient, in plain words, when Reception is still checking their details or could not confirm them. */
const props = defineProps<{ links: PortalLink[] }>();
const page = usePage<PortalPageProps>();
const phone = computed(() => page.props.portal?.help_phone ?? '');
const pending = computed(() => props.links.filter((l) => l.status === 'pending'));
const rejected = computed(() => props.links.filter((l) => l.status === 'rejected'));
</script>

<template>
    <div v-if="pending.length || rejected.length" class="grid gap-3">
        <Notice v-for="link in pending" :key="`p-${link.branch}`" tone="warning">
            <p class="font-semibold">We are confirming your details{{ link.branch ? ` at ${link.branch}` : '' }}</p>
            <p class="mt-1">
                You may already have a record with us, so Reception checks it is really you before showing any history. This usually takes one working
                day. Need it sooner? Call <a :href="`tel:${phone}`" class="font-semibold underline">{{ phone }}</a
                >.
            </p>
        </Notice>
        <Notice v-for="link in rejected" :key="`r-${link.branch}`" tone="danger">
            <p class="font-semibold">We could not confirm your details online{{ link.branch ? ` at ${link.branch}` : '' }}</p>
            <p class="mt-1">
                Please call <a :href="`tel:${phone}`" class="font-semibold underline">{{ phone }}</a> or visit Reception with a photo ID.
            </p>
        </Notice>
    </div>
</template>
