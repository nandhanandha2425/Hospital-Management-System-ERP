<script setup lang="ts">
import EmptyState from '@/components/patient/EmptyState.vue';
import Notice from '@/components/patient/Notice.vue';
import StepHeader from '@/components/patient/StepHeader.vue';
import PatientLayout from '@/layouts/PatientLayout.vue';
import { cn } from '@/lib/utils';
import type { PortalDoctor } from '@/types/patient';
import { Link, router } from '@inertiajs/vue3';
import { ArrowLeft, CalendarX2, Clock } from 'lucide-vue-next';

const props = defineProps<{
    doctor: PortalDoctor;
    days: Array<{ date: string; free: number; weekday: string; day: string }>;
    date: string | null;
    slots: Array<{ start: string; end: string; label: string }>;
    search_days: number;
    conflict: string | null;
}>();

function chooseDay(date: string) {
    router.get(
        `/patient/book/doctors/${props.doctor.id}`,
        { branch: props.doctor.branch_id, date },
        { preserveScroll: true, preserveState: true, replace: true, only: ['date', 'slots', 'days', 'conflict'] },
    );
}

function reviewHref(start: string): string {
    return `/patient/book/doctors/${props.doctor.id}/review?branch=${props.doctor.branch_id}&start=${encodeURIComponent(start)}`;
}
</script>

<template>
    <PatientLayout title="Pick a time">
        <StepHeader :step="2" title="Pick a time" />

        <div class="rounded-xl border border-border bg-card p-4">
            <p class="text-lg font-semibold">{{ doctor.name }}</p>
            <p class="text-base">{{ doctor.specialty }} · {{ doctor.branch }}</p>
            <Link href="/patient/book" class="mt-2 inline-flex min-h-11 items-center gap-1 text-base font-semibold text-primary underline">
                <ArrowLeft class="size-4" aria-hidden="true" />
                Change doctor
            </Link>
        </div>

        <Notice v-if="conflict" tone="warning" role="alert" class="mt-4">{{ conflict }}</Notice>

        <template v-if="days.some((d) => d.free > 0)">
            <h2 class="mt-6 text-lg font-semibold">Choose a day</h2>
            <div class="-mx-4 mt-3 overflow-x-auto px-4 pb-2">
                <div class="flex gap-2" role="list">
                    <button
                        v-for="d in days"
                        :key="d.date"
                        type="button"
                        role="listitem"
                        :disabled="d.free === 0"
                        :aria-pressed="d.date === date"
                        :class="
                            cn(
                                'flex min-h-20 min-w-[5.5rem] flex-col items-center justify-center rounded-xl border px-3 text-center',
                                d.date === date ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-card hover:bg-accent',
                                d.free === 0 && 'cursor-not-allowed opacity-50',
                            )
                        "
                        @click="chooseDay(d.date)"
                    >
                        <span class="text-base font-semibold">{{ d.weekday }}</span>
                        <span class="text-sm">{{ d.day }}</span>
                        <span class="text-xs">{{ d.free === 0 ? 'Full' : `${d.free} free` }}</span>
                    </button>
                </div>
            </div>

            <h2 class="mt-6 text-lg font-semibold">Choose a time</h2>
            <ul v-if="slots.length" class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4" aria-label="Free times">
                <li v-for="s in slots" :key="s.start">
                    <Link
                        :href="reviewHref(s.start)"
                        class="flex min-h-14 items-center justify-center gap-2 rounded-xl border border-primary/50 bg-card text-lg font-semibold text-primary hover:bg-secondary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    >
                        <Clock class="size-4" aria-hidden="true" />
                        {{ s.label }}
                    </Link>
                </li>
            </ul>
            <EmptyState v-else :icon="CalendarX2" title="No free times on this day" class="mt-3">Please choose another day.</EmptyState>
        </template>
        <EmptyState v-else :icon="CalendarX2" title="No free times right now" class="mt-6">
            This doctor has no free times in the next {{ search_days }} days. Please choose another doctor or call us.
        </EmptyState>
    </PatientLayout>
</template>
