<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import { appointmentTone } from '@/components/patient/appointmentTone';
import type { PortalAppointment } from '@/types/patient';
import { Link } from '@inertiajs/vue3';
import { ChevronRight } from 'lucide-vue-next';

defineProps<{ appointment: PortalAppointment }>();
</script>

<template>
    <Link
        :href="`/patient/appointments/${appointment.id}`"
        class="flex min-h-16 items-center gap-3 rounded-xl border border-border bg-card p-4 hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
    >
        <div class="min-w-0 flex-1">
            <p class="text-base font-semibold">{{ appointment.date_label }}, {{ appointment.time_label }}</p>
            <p class="truncate text-base">{{ appointment.doctor }} · {{ appointment.specialty }}</p>
            <p class="truncate text-sm text-muted-foreground">{{ appointment.branch }} · {{ appointment.reference }}</p>
        </div>
        <StatusPill :tone="appointmentTone(appointment.status)">{{ appointment.status_label }}</StatusPill>
        <ChevronRight class="size-5 shrink-0 text-muted-foreground" aria-hidden="true" />
    </Link>
</template>
