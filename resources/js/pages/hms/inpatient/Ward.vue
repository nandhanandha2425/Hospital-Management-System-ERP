<script setup lang="ts">
import { formatDate } from '@/components/hms/format';
import StatCard from '@/components/hms/StatCard.vue';
import StatusPill from '@/components/hms/StatusPill.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { Link } from '@inertiajs/vue3';
import { BedDouble, BedSingle, UserPlus } from 'lucide-vue-next';
import type { AdmissionRow, WardView } from './types';

defineProps<{
    counts: { total: number; available: number; occupied: number; out_of_service: number; admitted: number };
    wards: WardView[];
    admissions: AdmissionRow[];
    can: { admit: boolean; transfer: boolean; discharge: boolean };
    notice?: string | null;
}>();
</script>

<template>
    <HmsPage
        title="Ward and beds"
        description="Which beds are free, which are taken, and who is admitted."
        :breadcrumbs="[{ title: 'Ward and beds', href: '/ward' }]"
        :notice="notice"
    >
        <template #actions>
            <Button v-if="can.admit" as-child class="h-11">
                <Link href="/admissions/create"><UserPlus aria-hidden="true" /> Admit a patient</Link>
            </Button>
        </template>

        <section aria-label="Bed counts" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatCard label="Available beds" :value="counts.available" :hint="`of ${counts.total} beds`" data-testid="count-available" />
            <StatCard label="Occupied beds" :value="counts.occupied" data-testid="count-occupied" />
            <StatCard label="Out of service" :value="counts.out_of_service" data-testid="count-out-of-service" />
            <StatCard label="Admitted patients" :value="counts.admitted" data-testid="count-admitted" />
        </section>

        <Card v-for="ward in wards" :key="ward.id" :aria-labelledby="`ward-${ward.id}`">
            <CardHeader class="pb-3">
                <CardTitle :id="`ward-${ward.id}`" class="text-lg">{{ ward.name }}</CardTitle>
                <CardDescription> {{ ward.beds.filter((b) => b.state === 'available').length }} free of {{ ward.beds.length }} beds </CardDescription>
            </CardHeader>
            <CardContent>
                <ul class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4" :data-testid="`beds-${ward.name}`">
                    <li v-for="bed in ward.beds" :key="bed.id">
                        <!-- Free bed: a staff member who may admit can start an admission straight into it. -->
                        <component
                            :is="bed.state === 'available' && can.admit ? Link : bed.state === 'occupied' ? Link : 'div'"
                            :href="
                                bed.state === 'available' && can.admit
                                    ? `/admissions/create?bed_id=${bed.id}`
                                    : bed.state === 'occupied' && bed.admission_id
                                      ? `/admissions/${bed.admission_id}`
                                      : undefined
                            "
                            class="flex h-full min-h-24 flex-col justify-between gap-2 rounded-lg border p-3 text-sm"
                            :class="{
                                'border-primary/50 bg-accent hover:bg-accent/70': bed.state === 'available',
                                'bg-card hover:bg-muted': bed.state === 'occupied',
                                'bg-muted text-foreground/75': bed.state === 'out_of_service',
                            }"
                            :data-testid="`bed-${bed.code}`"
                            :data-state="bed.state"
                        >
                            <span class="flex flex-wrap items-center justify-between gap-2">
                                <span class="flex items-center gap-1.5 whitespace-nowrap font-semibold">
                                    <component :is="bed.state === 'occupied' ? BedDouble : BedSingle" class="size-4" aria-hidden="true" />
                                    {{ bed.code }}
                                </span>
                                <StatusPill :tone="bed.state === 'available' ? 'success' : bed.state === 'occupied' ? 'info' : 'neutral'">
                                    {{ bed.state === 'available' ? 'Available' : bed.state === 'occupied' ? 'Occupied' : 'Out of service' }}
                                </StatusPill>
                            </span>
                            <span v-if="bed.patient" class="grid">
                                <span class="font-medium">{{ bed.patient.name }}</span>
                                <span class="font-mono text-xs text-muted-foreground">{{ bed.patient.uhid }}</span>
                            </span>
                            <span v-else-if="bed.state === 'available'" class="text-sm text-foreground/80">
                                {{ can.admit ? 'Select to admit a patient here' : 'Free' }}
                            </span>
                        </component>
                    </li>
                </ul>
            </CardContent>
        </Card>
        <p v-if="!wards.length" class="rounded-lg border p-6 text-center text-sm text-muted-foreground">No wards are set up for your branch yet.</p>

        <Card aria-labelledby="admitted-heading">
            <CardHeader class="pb-3">
                <CardTitle id="admitted-heading" class="text-lg">Admitted patients</CardTitle>
            </CardHeader>
            <CardContent>
                <div v-if="admissions.length" class="overflow-x-auto">
                    <table class="w-full text-left text-sm" data-testid="admitted-table">
                        <thead class="text-xs text-muted-foreground">
                            <tr>
                                <th scope="col" class="py-2 pr-4 font-medium">Patient</th>
                                <th scope="col" class="py-2 pr-4 font-medium">Ward / bed</th>
                                <th scope="col" class="py-2 pr-4 font-medium">Admitted</th>
                                <th scope="col" class="py-2 pr-4 font-medium">Day</th>
                                <th scope="col" class="py-2 pr-4 font-medium">Doctor</th>
                                <th scope="col" class="py-2 font-medium"><span class="sr-only">Open</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="a in admissions" :key="a.id" class="border-t">
                                <td class="py-2 pr-4">
                                    <span class="font-medium">{{ a.patient.name }}</span>
                                    <span class="ml-2 font-mono text-xs text-muted-foreground">{{ a.patient.uhid }}</span>
                                </td>
                                <td class="py-2 pr-4">{{ a.ward_name }} / {{ a.bed_code }}</td>
                                <td class="py-2 pr-4">{{ formatDate(a.admitted_at) }}</td>
                                <td class="py-2 pr-4 tabular-nums">{{ a.days }}</td>
                                <td class="py-2 pr-4">{{ a.attending_doctor ?? 'Not assigned' }}</td>
                                <td class="py-2 text-right">
                                    <Button as-child size="sm" variant="outline" class="h-9">
                                        <Link :href="`/admissions/${a.id}`">Open</Link>
                                    </Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-else class="text-sm text-muted-foreground">Nobody is admitted right now.</p>
            </CardContent>
        </Card>
    </HmsPage>
</template>
