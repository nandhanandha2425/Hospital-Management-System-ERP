<script setup lang="ts">
import { selectClass } from '@/components/hms/styles';
import EmptyState from '@/components/patient/EmptyState.vue';
import Notice from '@/components/patient/Notice.vue';
import StepHeader from '@/components/patient/StepHeader.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PatientLayout from '@/layouts/PatientLayout.vue';
import { cn } from '@/lib/utils';
import type { PortalDoctor, PortalOption } from '@/types/patient';
import { Link, router } from '@inertiajs/vue3';
import { CalendarClock, ChevronRight, Search, Stethoscope } from 'lucide-vue-next';
import { computed, onBeforeUnmount, reactive, watch } from 'vue';

const props = defineProps<{
    filters: { q: string; specialty: string; branch: string };
    options: { specialties: PortalOption[]; branches: PortalOption[] };
    doctors: PortalDoctor[];
    search_days: number;
    notice: string | null;
}>();

const state = reactive({ ...props.filters });
let timer: number | undefined;

function apply() {
    const query: Record<string, string> = {};
    if (state.q.trim()) query.q = state.q.trim();
    if (state.specialty) query.specialty = state.specialty;
    if (state.branch) query.branch = state.branch;
    router.get('/patient/book', query, { preserveState: true, preserveScroll: true, replace: true, only: ['doctors', 'filters'] });
}

watch(
    () => state.q,
    () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(apply, 350);
    },
);
watch(() => [state.specialty, state.branch], apply);
onBeforeUnmount(() => window.clearTimeout(timer));

const filtered = computed(() => Boolean(state.q.trim() || state.specialty || state.branch));
const emptyHint = computed(() =>
    props.options.branches.length > 1
        ? 'Try another name, or choose "All specialties" and "All branches".'
        : 'Try another name or choose "All specialties".',
);

function timesHref(d: PortalDoctor): string {
    return `/patient/book/doctors/${d.id}?branch=${d.branch_id}`;
}
</script>

<template>
    <PatientLayout title="Book an appointment">
        <StepHeader :step="1" title="Choose a doctor" />

        <Notice v-if="notice" tone="warning" class="mb-5">{{ notice }}</Notice>

        <form class="grid gap-4 rounded-xl border border-border bg-card p-4" role="search" @submit.prevent="apply">
            <div class="grid gap-2">
                <Label for="q" class="text-base">Search by doctor name</Label>
                <div class="relative">
                    <Search class="pointer-events-none absolute left-3 top-1/2 size-5 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                    <Input id="q" v-model="state.q" type="search" placeholder="For example: Nandha" class="h-12 pl-10 text-lg md:text-lg" />
                </div>
            </div>
            <div class="grid gap-4" :class="options.branches.length > 1 ? 'sm:grid-cols-2' : ''">
                <div class="grid gap-2">
                    <Label for="specialty" class="text-base">Specialty</Label>
                    <select id="specialty" v-model="state.specialty" :class="cn(selectClass, 'h-12 text-lg md:text-lg')">
                        <option value="">All specialties</option>
                        <option v-for="s in options.specialties" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </div>
                <div v-if="options.branches.length > 1" class="grid gap-2">
                    <Label for="branch" class="text-base">Branch</Label>
                    <select id="branch" v-model="state.branch" :class="cn(selectClass, 'h-12 text-lg md:text-lg')">
                        <option value="">All branches</option>
                        <option v-for="b in options.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                </div>
            </div>
        </form>

        <p class="mt-5 text-sm text-muted-foreground" :class="{ 'sr-only': !doctors.length }" aria-live="polite">
            <template v-if="doctors.length">
                {{ doctors.length }} {{ doctors.length === 1 ? 'doctor' : 'doctors' }}, earliest free time first
            </template>
            <template v-else>No doctors found</template>
        </p>

        <ul v-if="doctors.length" class="mt-3 grid gap-3">
            <li v-for="d in doctors" :key="`${d.id}-${d.branch_id}`">
                <Link
                    :href="timesHref(d)"
                    class="flex min-h-20 items-center gap-4 rounded-xl border border-border bg-card p-4 hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                    <span class="flex size-12 shrink-0 items-center justify-center rounded-full bg-secondary text-primary">
                        <Stethoscope class="size-6" aria-hidden="true" />
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-lg font-semibold">{{ d.name }}</span>
                        <span class="block text-base">{{ d.specialty }}</span>
                        <span class="block text-sm text-muted-foreground">{{ d.branch }}</span>
                        <span v-if="d.earliest_label" class="mt-1 inline-flex items-center gap-1 text-base font-semibold text-primary">
                            <CalendarClock class="size-4" aria-hidden="true" />
                            Earliest: {{ d.earliest_label }}
                        </span>
                        <span v-else class="mt-1 block text-sm text-muted-foreground">No free times in the next {{ search_days }} days</span>
                    </span>
                    <ChevronRight class="size-6 shrink-0 text-muted-foreground" aria-hidden="true" />
                </Link>
            </li>
        </ul>
        <EmptyState v-else-if="filtered" :icon="Stethoscope" title="No doctors match" class="mt-3">{{ emptyHint }}</EmptyState>
        <EmptyState v-else :icon="Stethoscope" title="Online booking is not open yet" class="mt-3">
            No doctors are taking online bookings right now. Tap "Need help?" at the top to call Reception and book.
        </EmptyState>
    </PatientLayout>
</template>
