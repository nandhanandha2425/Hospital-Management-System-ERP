<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link } from '@inertiajs/vue3';
import { ChevronRight, UserCheck } from 'lucide-vue-next';

defineProps<{
    signups: Array<{
        id: string;
        name: string;
        age_label: string;
        gender: string;
        mobile_masked: string;
        branch: string;
        signed_up_at: string;
        matches: number;
    }>;
    status: string | null;
}>();

const breadcrumbs = [
    { title: 'Reception', href: '/dashboards/reception' },
    { title: 'Online sign-ups', href: '/reception/online-sign-ups' },
];
</script>

<template>
    <HmsPage
        title="Online sign-ups to confirm"
        description="Patients who signed up online and look like an existing record. Confirm who they are before anything is linked."
        :breadcrumbs="breadcrumbs"
        :notice="status"
    >
        <ul v-if="signups.length" class="grid gap-3">
            <li v-for="s in signups" :key="s.id">
                <Link
                    :href="`/reception/online-sign-ups/${s.id}`"
                    class="flex min-h-16 flex-wrap items-center gap-3 rounded-lg border border-border bg-card p-4 hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                    <div class="min-w-0 flex-1">
                        <p class="text-base font-semibold">{{ s.name }}</p>
                        <p class="text-sm text-muted-foreground">
                            {{ s.age_label }} · <span class="capitalize">{{ s.gender }}</span> · {{ s.mobile_masked }} · {{ s.branch }}
                        </p>
                        <p class="text-sm text-muted-foreground">Signed up {{ s.signed_up_at }}</p>
                    </div>
                    <StatusPill tone="warning">{{ s.matches }} possible {{ s.matches === 1 ? 'match' : 'matches' }}</StatusPill>
                    <ChevronRight class="size-5 text-muted-foreground" aria-hidden="true" />
                </Link>
            </li>
        </ul>
        <div v-else class="rounded-lg border border-dashed border-border p-8 text-center text-muted-foreground">
            <UserCheck class="mx-auto mb-2 size-8 text-primary" aria-hidden="true" />
            No online sign-ups are waiting. New ones appear here.
        </div>
    </HmsPage>
</template>
