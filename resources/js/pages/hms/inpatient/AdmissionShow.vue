<script setup lang="ts">
import { formatDate, formatTime } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { selectClass, textareaClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { ArrowRightLeft, LogOut } from 'lucide-vue-next';
import { computed } from 'vue';
import { groupBeds, type AdmissionEventRow, type AdmissionRow, type FreeBed } from './types';

const props = defineProps<{
    admission: AdmissionRow & {
        reason: string;
        admitted_by: string | null;
        discharged_at: string | null;
        discharged_by: string | null;
        discharge_note: string | null;
    };
    events: AdmissionEventRow[];
    available_beds: FreeBed[];
    can: { transfer: boolean; discharge: boolean };
    endpoints: { ward: string; transfer: string; discharge: string };
    notice?: string | null;
}>();

const transfer = useForm({ bed_id: '', reason: '' });
const discharge = useForm({ note: '' });
const groups = computed(() => groupBeds(props.available_beds));
const eventLabel = { admitted: 'Admitted', transferred: 'Moved to another bed', discharged: 'Discharged' } as const;

function moveBed() {
    if (transfer.bed_id && transfer.reason.trim().length >= 5 && !transfer.processing) {
        transfer.post(props.endpoints.transfer, { preserveScroll: true, onSuccess: () => transfer.reset() });
    }
}
function dischargePatient() {
    if (discharge.note.trim().length >= 5 && !discharge.processing) discharge.post(props.endpoints.discharge, { preserveScroll: true });
}
const stamp = (iso: string) => `${formatDate(iso)}, ${formatTime(iso)}`;
</script>

<template>
    <HmsPage
        title="Admission"
        :breadcrumbs="[
            { title: 'Ward and beds', href: endpoints.ward },
            { title: 'Admission', href: '#' },
        ]"
        :notice="notice"
    >
        <Card>
            <CardContent class="flex flex-wrap items-center justify-between gap-4 p-4">
                <div class="grid gap-1">
                    <p class="text-lg font-semibold" data-testid="admission-patient">
                        {{ admission.patient.name }} <span class="font-mono text-sm">{{ admission.patient.uhid }}</span>
                    </p>
                    <p class="text-sm text-muted-foreground">
                        <template v-if="admission.status === 'admitted'">
                            Now in
                            <strong class="text-foreground" data-testid="current-bed">{{ admission.ward_name }} / {{ admission.bed_code }}</strong> ·
                            day {{ admission.days }}
                        </template>
                        <template v-else>Discharged {{ admission.discharged_at ? stamp(admission.discharged_at) : '' }}</template>
                    </p>
                    <p class="text-sm text-muted-foreground">Reason: {{ admission.reason }}</p>
                    <p class="text-sm text-muted-foreground">Attending doctor: {{ admission.attending_doctor ?? 'Not assigned' }}</p>
                </div>
                <StatusPill :tone="admission.status === 'admitted' ? 'info' : 'neutral'" data-testid="admission-status">
                    {{ admission.status === 'admitted' ? 'Admitted' : 'Discharged' }}
                </StatusPill>
            </CardContent>
        </Card>

        <div class="grid items-start gap-6 lg:grid-cols-2">
            <Card aria-labelledby="history-heading">
                <CardHeader class="pb-3">
                    <CardTitle id="history-heading" class="text-lg">History</CardTitle>
                    <CardDescription>Every admission, bed move and discharge, with who did it.</CardDescription>
                </CardHeader>
                <CardContent>
                    <ol class="grid gap-3" data-testid="history">
                        <li v-for="event in events" :key="event.id" class="rounded-md border p-3 text-sm" :data-event="event.type">
                            <p class="font-medium">
                                {{ eventLabel[event.type] }}
                                <span v-if="event.type === 'admitted'"> into {{ event.to_bed }}</span>
                                <span v-else-if="event.type === 'transferred'"> from {{ event.from_bed }} to {{ event.to_bed }}</span>
                                <span v-else> from {{ event.from_bed }}</span>
                            </p>
                            <p class="text-muted-foreground">{{ stamp(event.at) }} · {{ event.by ?? 'Unknown' }}</p>
                            <p v-if="event.reason" class="mt-1">{{ event.reason }}</p>
                        </li>
                    </ol>
                </CardContent>
            </Card>

            <div class="grid gap-6">
                <Card v-if="can.transfer" aria-labelledby="transfer-heading">
                    <CardHeader class="pb-3">
                        <CardTitle id="transfer-heading" class="text-lg">Move to another bed</CardTitle>
                        <CardDescription>The current bed stays with the patient until the move succeeds.</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form class="grid gap-4" @submit.prevent="moveBed">
                            <FormField id="transfer-bed" label="New bed" required :error="transfer.errors.bed_id">
                                <template #default="{ id, aria }">
                                    <select :id="id" v-model="transfer.bed_id" v-bind="aria" :class="[selectClass, 'h-11']" required>
                                        <option value="" disabled>{{ available_beds.length ? 'Choose a free bed' : 'No free beds' }}</option>
                                        <optgroup v-for="group in groups" :key="group.ward" :label="group.ward">
                                            <option v-for="bed in group.beds" :key="bed.id" :value="bed.id">{{ group.ward }} / {{ bed.code }}</option>
                                        </optgroup>
                                    </select>
                                </template>
                            </FormField>
                            <FormField
                                id="transfer-reason"
                                label="Reason for the move"
                                required
                                hint="At least 5 characters."
                                :error="transfer.errors.reason"
                            >
                                <template #default="{ id, aria }">
                                    <textarea
                                        :id="id"
                                        v-model="transfer.reason"
                                        v-bind="aria"
                                        rows="2"
                                        maxlength="500"
                                        :class="textareaClass"
                                        required
                                    />
                                </template>
                            </FormField>
                            <div>
                                <Button
                                    type="submit"
                                    class="h-11"
                                    :disabled="transfer.processing || !transfer.bed_id || transfer.reason.trim().length < 5"
                                >
                                    <ArrowRightLeft aria-hidden="true" />
                                    {{ transfer.processing ? 'Moving…' : 'Move patient' }}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card v-if="can.discharge" aria-labelledby="discharge-heading">
                    <CardHeader class="pb-3">
                        <CardTitle id="discharge-heading" class="text-lg">Discharge</CardTitle>
                        <CardDescription>Discharging frees the bed straight away.</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form class="grid gap-4" @submit.prevent="dischargePatient">
                            <FormField
                                id="discharge-note"
                                label="Discharge note"
                                required
                                hint="At least 5 characters."
                                :error="discharge.errors.note"
                            >
                                <template #default="{ id, aria }">
                                    <textarea
                                        :id="id"
                                        v-model="discharge.note"
                                        v-bind="aria"
                                        rows="3"
                                        maxlength="1000"
                                        :class="textareaClass"
                                        required
                                    />
                                </template>
                            </FormField>
                            <div>
                                <Button type="submit" class="h-11" :disabled="discharge.processing || discharge.note.trim().length < 5">
                                    <LogOut aria-hidden="true" />
                                    {{ discharge.processing ? 'Discharging…' : 'Discharge patient' }}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <p v-if="admission.status === 'discharged'" class="rounded-lg border p-4 text-sm text-muted-foreground">
                    This admission is closed. Discharged by {{ admission.discharged_by ?? 'unknown' }}.
                    <span v-if="admission.discharge_note">Note: {{ admission.discharge_note }}</span>
                </p>
                <Button as-child variant="outline" class="h-11 w-fit"><Link :href="endpoints.ward">Back to ward</Link></Button>
            </div>
        </div>
    </HmsPage>
</template>
