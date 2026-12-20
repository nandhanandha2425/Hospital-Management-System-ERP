<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalLink } from '@/types/patient';

defineProps<{ name: string; mobile: string; mobile_verified_at: string; links: PortalLink[] }>();
</script>

<template>
    <PatientLayout title="My profile">
        <h1 class="text-2xl font-semibold">My profile</h1>

        <div class="mt-4 rounded-xl border border-border bg-card p-4">
            <dl class="grid gap-4 text-base">
                <div>
                    <dt class="text-sm text-muted-foreground">Name</dt>
                    <dd class="text-lg font-semibold">{{ name }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-muted-foreground">Mobile number</dt>
                    <dd class="flex flex-wrap items-center gap-2 text-lg font-semibold">
                        {{ mobile }}
                        <StatusPill tone="success">Verified</StatusPill>
                    </dd>
                    <dd class="text-sm text-muted-foreground">Verified by SMS on {{ mobile_verified_at }}</dd>
                </div>
                <div v-for="link in links" :key="link.branch">
                    <dt class="text-sm text-muted-foreground">Patient ID (UHID){{ links.length > 1 ? ` at ${link.branch}` : '' }}</dt>
                    <dd v-if="link.status === 'active'" class="text-lg font-semibold tracking-wide">{{ link.uhid }}</dd>
                    <dd v-else-if="link.status === 'pending'"><StatusPill tone="warning">Reception is confirming your details</StatusPill></dd>
                    <dd v-else><StatusPill tone="danger">Please contact Reception</StatusPill></dd>
                    <dd v-if="links.length === 1" class="text-sm text-muted-foreground">{{ link.branch }}</dd>
                </div>
            </dl>
        </div>

        <p class="mt-6 text-base text-muted-foreground">
            Something wrong? To correct your name, date of birth or mobile number, please contact Reception with a photo ID.
        </p>
    </PatientLayout>
</template>
