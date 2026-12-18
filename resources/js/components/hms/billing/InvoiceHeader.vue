<script setup lang="ts">
import { sexShort } from '@/components/hms/format';

defineProps<{
    patient: { uhid: string | null; name: string | null; sex: 'female' | 'male' | 'other' | null; age: number | null };
    encounter: { token: string; date: string | null; doctor: string | null } | null;
}>();
</script>

<template>
    <dl class="grid gap-x-6 gap-y-1 rounded-lg border bg-card p-4 text-sm sm:grid-cols-[max-content_1fr_max-content_1fr]">
        <dt class="text-muted-foreground">Patient</dt>
        <dd>
            {{ patient.name }} · <span class="font-mono">{{ patient.uhid }}</span>
            <span v-if="patient.sex"> · {{ patient.age ?? '?' }}{{ sexShort[patient.sex] }}</span>
        </dd>
        <template v-if="encounter">
            <dt class="text-muted-foreground">Visit</dt>
            <dd>{{ encounter.date }} · {{ encounter.token }} · {{ encounter.doctor }}</dd>
        </template>
    </dl>
</template>
