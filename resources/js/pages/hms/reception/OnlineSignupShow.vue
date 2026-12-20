<script setup lang="ts">
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { touchButton } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    signup: {
        id: string;
        status: 'pending' | 'active' | 'rejected';
        name: string;
        dob: string;
        age_label: string;
        gender: string;
        mobile: string;
        branch: string;
        signed_up_at: string;
        reviewed_by: string | null;
        outcome: string | null;
    };
    candidates: Array<{
        id: string;
        uhid: string;
        name: string;
        gender: string;
        age_label: string;
        dob: string | null;
        mobile_masked: string;
        mobile_matches: boolean;
        last_visit: string | null;
        linked_to_other_account: boolean;
    }>;
    min_reason: number;
}>();

const page = usePage<{ errors: Record<string, string> }>();
const errors = computed(() => page.props.errors ?? {});
const busy = ref(false);
const newRecordOpen = ref(false);
const rejectOpen = ref(false);

const breadcrumbs = [
    { title: 'Reception', href: '/dashboards/reception' },
    { title: 'Online sign-ups', href: '/reception/online-sign-ups' },
    { title: 'Confirm identity', href: '#' },
];

function post(path: string, data: Record<string, string>) {
    busy.value = true;
    router.post(`/reception/online-sign-ups/${props.signup.id}/${path}`, data, { preserveScroll: true, onFinish: () => (busy.value = false) });
}

function link(patientId: string) {
    if (!window.confirm('Link this online account to the chosen record? The patient will then see that record online.')) return;
    post('link', { patient_id: patientId });
}
</script>

<template>
    <HmsPage title="Confirm an online sign-up" :breadcrumbs="breadcrumbs">
        <section class="rounded-lg border border-border bg-card p-4" aria-labelledby="who">
            <h2 id="who" class="text-lg font-semibold">Who signed up</h2>
            <dl class="mt-2 grid gap-x-6 gap-y-1 text-base sm:grid-cols-[10rem_1fr]">
                <dt class="text-muted-foreground">Name</dt>
                <dd class="font-semibold">{{ signup.name }}</dd>
                <dt class="text-muted-foreground">Date of birth</dt>
                <dd>{{ signup.dob }} ({{ signup.age_label }})</dd>
                <dt class="text-muted-foreground">Gender</dt>
                <dd class="capitalize">{{ signup.gender }}</dd>
                <dt class="text-muted-foreground">Verified mobile</dt>
                <dd>
                    <a :href="`tel:+91${signup.mobile}`" class="font-semibold underline">{{ signup.mobile }}</a>
                </dd>
                <dt class="text-muted-foreground">Branch</dt>
                <dd>{{ signup.branch }}</dd>
                <dt class="text-muted-foreground">Signed up</dt>
                <dd>{{ signup.signed_up_at }}</dd>
            </dl>
            <p class="mt-3 text-sm text-muted-foreground">
                Call the patient or check their photo ID at the desk. A shared mobile number alone does not prove who someone is.
            </p>
        </section>

        <p v-if="signup.status !== 'pending'" class="rounded-md border border-border bg-muted p-3 text-base">
            Already decided{{ signup.reviewed_by ? ` by ${signup.reviewed_by}` : '' }}: {{ signup.outcome?.replaceAll('_', ' ') }}.
        </p>

        <template v-else>
            <section aria-labelledby="matches">
                <h2 id="matches" class="text-lg font-semibold">Existing records that look similar</h2>
                <p v-if="errors.patient_id" role="alert" class="mt-2 text-sm text-red-600">{{ errors.patient_id }}</p>
                <p v-if="errors.link" role="alert" class="mt-2 text-sm text-red-600">{{ errors.link }}</p>
                <ul class="mt-3 grid gap-3">
                    <li v-for="c in candidates" :key="c.id" class="flex flex-wrap items-center gap-3 rounded-lg border border-border bg-card p-4">
                        <div class="min-w-0 flex-1">
                            <p class="text-base font-semibold">
                                {{ c.name }} <span class="font-normal text-muted-foreground">· {{ c.uhid }}</span>
                            </p>
                            <p class="text-sm text-muted-foreground">
                                {{ c.dob ?? 'DOB not recorded' }} ({{ c.age_label }}) · <span class="capitalize">{{ c.gender }}</span> ·
                                {{ c.mobile_masked }}
                                <StatusPill v-if="c.mobile_matches" tone="info" class="ml-1">Same mobile</StatusPill>
                            </p>
                            <p class="text-sm text-muted-foreground">Last visit: {{ c.last_visit ?? 'none' }}</p>
                        </div>
                        <StatusPill v-if="c.linked_to_other_account" tone="neutral">Already linked to another account</StatusPill>
                        <Button v-else :class="touchButton" :disabled="busy" @click="link(c.id)">This is the same person: link</Button>
                    </li>
                </ul>
                <p v-if="!candidates.length" class="mt-2 text-sm text-muted-foreground">The earlier matches are no longer available.</p>
            </section>

            <section class="flex flex-wrap gap-3 border-t border-border pt-4" aria-label="Other decisions">
                <Button variant="outline" :class="touchButton" :disabled="busy" @click="newRecordOpen = true"
                    >Different person: create a new record</Button
                >
                <Button variant="outline" :class="touchButton" class="text-red-700" :disabled="busy" @click="rejectOpen = true">
                    Cannot confirm: do not link
                </Button>
            </section>
            <p v-if="errors.reason" role="alert" class="text-sm text-red-600">{{ errors.reason }}</p>
        </template>

        <ReasonDialog
            v-model:open="newRecordOpen"
            title="Create a new patient record"
            description="Use this when the person is NOT any of the records above. A new UHID is created and linked to their online account."
            confirm-label="Create record"
            :min-length="min_reason"
            :suggestions="['Different person: confirmed by phone', 'Different person: checked photo ID at desk']"
            @confirm="(reason) => post('new-record', { reason })"
        />
        <ReasonDialog
            v-model:open="rejectOpen"
            title="Do not link this sign-up"
            description="The patient is asked to call or visit Reception. Nothing is linked."
            confirm-label="Do not link"
            destructive
            :min-length="min_reason"
            :suggestions="['Could not reach the patient to confirm', 'Details do not match the photo ID']"
            @confirm="(reason) => post('reject', { reason })"
        />
    </HmsPage>
</template>
