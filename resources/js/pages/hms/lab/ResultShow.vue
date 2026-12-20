<script setup lang="ts">
import { formatDate, formatTime } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import ReleaseToPatient from '@/components/hms/labResults/ReleaseToPatient.vue';
import ResultFlag from '@/components/hms/labResults/ResultFlag.vue';
import type { LabResultVersion, ResultShowProps } from '@/components/hms/labResults/types';
import StatusPill from '@/components/hms/StatusPill.vue';
import { textareaClass, touchButton, touchInput } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router } from '@inertiajs/vue3';
import { AlertOctagon, History, PencilLine } from 'lucide-vue-next';
import { computed, reactive, ref } from 'vue';

/**
 * One lab item. Doctors see the current APPROVED version only, and the treating doctor can release it
 * to the patient's online account. Lab staff see every version with who entered, approved, released or
 * returned it, and may enter a correction (a new version that needs approval and its own release).
 */
const props = defineProps<ResultShowProps>();

const when = (iso: string | null) => (iso ? `${formatDate(iso)}, ${formatTime(iso)}` : '');
const statusLabel: Record<string, string> = { entered: 'Awaiting approval', approved: 'Approved', returned: 'Returned', superseded: 'Superseded' };
const statusTone = (s: string) => (s === 'approved' ? 'success' : s === 'entered' ? 'info' : 'neutral') as 'success' | 'info' | 'neutral';

const current = computed<LabResultVersion | null>(() =>
    props.view === 'clinician' ? props.item.result : (props.item.versions.find((v) => v.status === 'approved') ?? null),
);

const amendOpen = ref(false);
const amend = reactive({ value: '', comment: '', amend_reason: '' });
const errors = ref<Record<string, string>>({});
const busy = ref(false);

function submitAmend() {
    if (props.view !== 'laboratory' || !props.amend_url) return;
    errors.value = {};
    router.post(
        props.amend_url,
        { value: amend.value.trim(), comment: amend.comment.trim() || null, amend_reason: amend.amend_reason.trim() },
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
            onSuccess: () => {
                amendOpen.value = false;
                Object.assign(amend, { value: '', comment: '', amend_reason: '' });
            },
            onError: (e) => (errors.value = e),
        },
    );
}
</script>

<template>
    <HmsPage title="Lab result" :breadcrumbs="props.breadcrumbs">
        <Card :class="current?.critical ? 'border-2 border-red-500' : ''">
            <CardHeader>
                <CardTitle class="flex flex-wrap items-center gap-2">
                    {{ props.item.test_name }}
                    <span class="font-mono text-sm text-muted-foreground">{{ props.item.accession_no }}</span>
                    <StatusPill v-if="current?.amended" tone="info" :icon="PencilLine">Amended</StatusPill>
                    <StatusPill v-if="props.view === 'clinician' && props.item.correction_pending" tone="warning" :icon="History">
                        Correction pending
                    </StatusPill>
                </CardTitle>
                <CardDescription>
                    {{ props.patient.uhid }} · {{ props.patient.full_name }} · {{ props.patient.age_label }} · ordered by
                    {{ props.item.ordered_by }} on {{ when(props.item.ordered_at) }}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <div v-if="current" class="grid gap-2">
                    <p
                        v-if="current.critical"
                        role="alert"
                        class="flex items-center gap-2 rounded-md bg-red-50 p-2 font-bold text-red-900 dark:bg-red-950 dark:text-red-100"
                    >
                        <AlertOctagon class="size-5" aria-hidden="true" /> Critical result
                    </p>
                    <p class="flex flex-wrap items-center gap-2 text-lg">
                        <span class="font-mono text-2xl font-semibold">{{ current.value }}</span>
                        <span v-if="current.unit">{{ current.unit }}</span>
                        <ResultFlag :flag="current.flag" :label="current.flag_label" />
                    </p>
                    <p class="text-sm text-muted-foreground">Reference range: {{ current.ref_range ?? 'Not set' }}</p>
                    <p v-if="current.comment" class="text-sm">Comment: {{ current.comment }}</p>
                    <p v-if="current.amended" class="text-sm">Reason for correction: {{ current.amend_reason }}</p>
                    <p class="text-sm text-muted-foreground">
                        Entered by {{ current.entered_by }} on {{ when(current.entered_at) }}. Approved by {{ current.approved_by }} on
                        {{ when(current.approved_at) }}.
                    </p>
                    <ReleaseToPatient v-if="props.view === 'clinician'" :item="props.item" :patient-name="props.patient.full_name" class="mt-2" />
                    <p v-else-if="current.released_by" class="text-sm text-muted-foreground">
                        Released to the patient by {{ current.released_by }} on {{ when(current.released_at) }}.
                    </p>
                    <p v-else class="text-sm text-muted-foreground">Not yet released to the patient.</p>
                </div>
                <p v-else class="text-sm text-muted-foreground">No approved result yet.</p>
            </CardContent>
        </Card>

        <template v-if="props.view === 'laboratory'">
            <Card v-if="props.amend_url">
                <CardHeader>
                    <CardTitle class="text-base">Correct this result</CardTitle>
                    <CardDescription>
                        Adds a new version. Doctors keep seeing the current approved result until another senior technician approves the correction.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <Button v-if="!amendOpen" type="button" variant="outline" :class="touchButton" @click="amendOpen = true"
                        >Enter a correction</Button
                    >
                    <form v-else class="grid max-w-xl gap-3" @submit.prevent="submitAmend">
                        <FormField
                            id="amend-value"
                            :label="`Corrected result${props.test?.unit ? ` (${props.test.unit})` : ''}`"
                            required
                            :hint="props.test?.ref_range ? `Reference: ${props.test.ref_range}` : undefined"
                            :error="errors.value ?? errors.conflict ?? null"
                        >
                            <template #default="{ id, aria }">
                                <Input :id="id" v-model="amend.value" v-bind="aria" autocomplete="off" :class="touchInput" />
                            </template>
                        </FormField>
                        <FormField id="amend-reason" label="Reason for correction" required :error="errors.amend_reason ?? null">
                            <template #default="{ id, aria }">
                                <textarea :id="id" v-model="amend.amend_reason" v-bind="aria" rows="2" :class="textareaClass" />
                            </template>
                        </FormField>
                        <FormField id="amend-comment" label="Comment (optional)" :error="errors.comment ?? null">
                            <template #default="{ id, aria }">
                                <textarea :id="id" v-model="amend.comment" v-bind="aria" rows="2" :class="textareaClass" />
                            </template>
                        </FormField>
                        <div class="flex gap-2">
                            <Button type="submit" :class="touchButton" :disabled="busy">Save correction for approval</Button>
                            <Button type="button" variant="outline" :class="touchButton" @click="amendOpen = false">Cancel</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle class="text-base">History</CardTitle>
                    <CardDescription>Every version of this result, newest first. Nothing is ever deleted.</CardDescription>
                </CardHeader>
                <CardContent>
                    <ol class="divide-y rounded-md border">
                        <li v-for="v in props.item.versions" :key="v.id" class="grid gap-1 p-3 text-sm">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold">Version {{ v.version }}</span>
                                <StatusPill :tone="statusTone(v.status)">{{ statusLabel[v.status] }}</StatusPill>
                                <span class="font-mono">{{ v.value }} {{ v.unit }}</span>
                                <ResultFlag :flag="v.flag" :label="v.flag_label" />
                            </div>
                            <p class="text-muted-foreground">Entered by {{ v.entered_by }} on {{ when(v.entered_at) }}</p>
                            <p v-if="v.approved_by" class="text-muted-foreground">Approved by {{ v.approved_by }} on {{ when(v.approved_at) }}</p>
                            <p v-if="v.released_by" class="text-muted-foreground">
                                Released to the patient by {{ v.released_by }} on {{ when(v.released_at) }}
                            </p>
                            <p v-if="v.returned_by" class="text-muted-foreground">
                                Returned by {{ v.returned_by }} on {{ when(v.returned_at) }}: {{ v.return_reason }}
                            </p>
                            <p v-if="v.amend_reason" class="text-muted-foreground">Correction reason: {{ v.amend_reason }}</p>
                        </li>
                    </ol>
                </CardContent>
            </Card>
        </template>
    </HmsPage>
</template>
