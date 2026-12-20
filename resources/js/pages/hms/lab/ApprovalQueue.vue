<script setup lang="ts">
import { formatTime } from '@/components/hms/format';
import ResultFlag from '@/components/hms/labResults/ResultFlag.vue';
import type { ApprovalRow } from '@/components/hms/labResults/types';
import ReasonDialog from '@/components/hms/ReasonDialog.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { touchButton } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router, usePage } from '@inertiajs/vue3';
import { PencilLine, UserX } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/**
 * Second-person approval. Results you entered are listed but have NO approve/return buttons;
 * the server refuses them anyway (the rule is checked against the stored entrant).
 */
const props = defineProps<{ results: ApprovalRow[]; generated_at: string; breadcrumbs?: Array<{ title: string; href: string }> }>();

const notice = ref<string | null>(null);
const busyId = ref<string | null>(null);
const returning = ref<ApprovalRow | null>(null);
const page = usePage();
const conflict = computed(() => (page.props.errors as Record<string, string> | undefined)?.conflict ?? null);

function approve(row: ApprovalRow) {
    router.post(
        row.approve_url,
        {},
        {
            preserveScroll: true,
            onStart: () => (busyId.value = row.result.id),
            onFinish: () => (busyId.value = null),
            onSuccess: () => (notice.value = `${row.test_name} (${row.accession_no ?? 'no accession'}) approved.`),
        },
    );
}

function sendBack(reason: string) {
    const row = returning.value;
    if (!row) return;
    router.post(
        row.return_url,
        { reason },
        {
            preserveScroll: true,
            onStart: () => (busyId.value = row.result.id),
            onFinish: () => (busyId.value = null),
            onSuccess: () => (notice.value = `${row.test_name} returned to the bench.`),
        },
    );
}
</script>

<template>
    <HmsPage
        title="Result approval"
        description="Check each result before doctors can see it. You cannot approve a result you entered. Patients see a result only after their doctor releases it."
        :breadcrumbs="props.breadcrumbs"
        :notice="notice"
    >
        <p
            v-if="conflict"
            role="alert"
            class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-900 dark:bg-red-950 dark:text-red-100"
        >
            {{ conflict }}
        </p>
        <p v-if="!props.results.length" class="rounded-md border p-6 text-center text-muted-foreground">No results are waiting for approval.</p>

        <div class="grid gap-4">
            <Card
                v-for="row in props.results"
                :key="row.result.id"
                :class="row.result.critical ? 'border-2 border-red-500' : ''"
                :aria-label="`${row.test_name} for ${row.patient.uhid}`"
            >
                <CardHeader>
                    <CardTitle class="flex flex-wrap items-center gap-2 text-base">
                        {{ row.test_name }}
                        <span class="font-mono text-sm text-muted-foreground">{{ row.accession_no }}</span>
                        <StatusPill v-if="row.priority === 'urgent'" tone="danger">Urgent</StatusPill>
                        <StatusPill v-if="row.result.amended" tone="info" :icon="PencilLine">Correction (v{{ row.result.version }})</StatusPill>
                    </CardTitle>
                    <CardDescription>{{ row.patient.uhid }} · {{ row.patient.full_name }} · {{ row.patient.age_label }}</CardDescription>
                </CardHeader>
                <CardContent class="grid gap-3">
                    <dl class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[max-content_1fr]">
                        <dt class="text-muted-foreground">Result</dt>
                        <dd class="flex flex-wrap items-center gap-2">
                            <span class="font-mono text-base font-semibold">{{ row.result.value }}</span>
                            <span v-if="row.result.unit">{{ row.result.unit }}</span>
                            <ResultFlag :flag="row.result.flag" :label="row.result.flag_label" />
                        </dd>
                        <dt class="text-muted-foreground">Reference</dt>
                        <dd>{{ row.result.ref_range ?? 'Not set' }}</dd>
                        <template v-if="row.result.comment">
                            <dt class="text-muted-foreground">Comment</dt>
                            <dd>{{ row.result.comment }}</dd>
                        </template>
                        <dt class="text-muted-foreground">Entered by</dt>
                        <dd>
                            <span class="font-medium">{{ row.result.entered_by }}</span> at {{ formatTime(row.result.entered_at) }}
                            <span v-if="row.entered_by_me"> (you)</span>
                        </dd>
                        <template v-if="row.result.amended">
                            <dt class="text-muted-foreground">Reason for correction</dt>
                            <dd>{{ row.result.amend_reason }}</dd>
                        </template>
                        <template v-if="row.previous">
                            <dt class="text-muted-foreground">Current approved result</dt>
                            <dd>
                                v{{ row.previous.version }}: <span class="font-mono">{{ row.previous.value }}</span> {{ row.previous.unit }} (approved
                                by {{ row.previous.approved_by }})
                            </dd>
                        </template>
                    </dl>

                    <div v-if="row.can_approve" class="flex flex-wrap gap-2">
                        <Button type="button" :class="touchButton" :disabled="busyId === row.result.id" @click="approve(row)"
                            >Approve for doctors</Button
                        >
                        <Button type="button" variant="outline" :class="touchButton" :disabled="busyId === row.result.id" @click="returning = row">
                            Return for correction
                        </Button>
                    </div>
                    <p v-else class="flex items-center gap-2 text-sm text-muted-foreground">
                        <UserX class="size-4" aria-hidden="true" />
                        <span v-if="row.entered_by_me">You entered this result, so another senior technician must approve it.</span>
                        <span v-else>You cannot approve this result.</span>
                    </p>
                </CardContent>
            </Card>
        </div>

        <ReasonDialog
            :open="returning !== null"
            title="Return result for correction"
            description="The result goes back to the bench. The technician sees your reason."
            confirm-label="Return result"
            reason-label="Reason"
            :min-length="5"
            :suggestions="['Value implausible, please re-run', 'Wrong unit entered', 'Sample ID mismatch, please recheck']"
            @update:open="(v: boolean) => (returning = v ? returning : null)"
            @confirm="sendBack"
        />
    </HmsPage>
</template>
