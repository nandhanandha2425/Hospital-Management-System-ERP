<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { VitalsPayload } from '@/types/hms';
import { computed, reactive, ref, watch } from 'vue';
import FormField from './FormField.vue';
import { touchButton, touchInput } from './styles';
import { bmi, parseVital, validateVitals, VITAL_RANGES, type VitalKey } from './vitals';

/**
 * Quick vitals entry (BP, pulse, temperature, weight, height, SpO2) with plausibility errors (block save)
 * and reference-range warnings (advisory). The server re-validates; this only helps the user catch typos.
 */
const props = defineProps<{
    encounterId: string;
    busy?: boolean;
    serverErrors?: Partial<Record<VitalKey, string>>;
}>();

const emit = defineEmits<{ (e: 'submit', payload: VitalsPayload): void }>();

const blank = (): Record<VitalKey, string> => ({ systolic: '', diastolic: '', pulse: '', temperature_c: '', weight_kg: '', height_cm: '', spo2: '' });
const values = reactive<Record<VitalKey, string>>(blank());
const submitted = ref(false);
const touched = reactive<Partial<Record<VitalKey, boolean>>>({});

watch(
    () => props.encounterId,
    () => {
        Object.assign(values, blank());
        Object.keys(touched).forEach((k) => delete touched[k as VitalKey]);
        submitted.value = false;
    },
);

const validation = computed(() => validateVitals(values));
const showError = (k: VitalKey) =>
    submitted.value || touched[k] ? (validation.value.errors[k] ?? props.serverErrors?.[k] ?? null) : (props.serverErrors?.[k] ?? null);
const showWarning = (k: VitalKey) => (validation.value.errors[k] ? null : (validation.value.warnings[k] ?? null));
const bmiValue = computed(() => {
    const w = parseVital(values.weight_kg);
    const h = parseVital(values.height_cm);
    return w && h && !Number.isNaN(w) && !Number.isNaN(h) ? bmi(w, h) : null;
});
const hasErrors = computed(() => Object.keys(validation.value.errors).length > 0);
const warningCount = computed(() => Object.keys(validation.value.warnings).length);

const order: VitalKey[] = ['systolic', 'diastolic', 'pulse', 'temperature_c', 'spo2', 'weight_kg', 'height_cm'];

function submit() {
    submitted.value = true;
    if (!validation.value.hasAnyValue) {
        document.getElementById(`${props.encounterId}-systolic`)?.focus();
        return;
    }
    if (hasErrors.value) {
        const first = order.find((k) => validation.value.errors[k]);
        if (first) document.getElementById(`${props.encounterId}-${first}`)?.focus();
        return;
    }
    const n = (k: VitalKey) => parseVital(values[k]);
    emit('submit', {
        encounter_id: props.encounterId,
        systolic: n('systolic'),
        diastolic: n('diastolic'),
        pulse: n('pulse'),
        temperature_c: n('temperature_c'),
        weight_kg: n('weight_kg'),
        height_cm: n('height_cm'),
        spo2: n('spo2'),
    });
}

const fieldLabel = (k: VitalKey) => `${VITAL_RANGES[k].label} (${VITAL_RANGES[k].unit})`;
const rangeHint = (k: VitalKey) => {
    const r = VITAL_RANGES[k];
    return `Accepts ${r.hardMin} to ${r.hardMax}`;
};
</script>

<template>
    <form novalidate class="grid gap-4" @submit.prevent="submit">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <FormField
                v-for="k in order"
                :id="`${encounterId}-${k}`"
                :key="k"
                :label="fieldLabel(k)"
                :hint="rangeHint(k)"
                :error="showError(k)"
                :warning="showWarning(k)"
            >
                <template #default="{ id, aria }">
                    <Input
                        :id="id"
                        v-model="values[k]"
                        v-bind="aria"
                        type="text"
                        inputmode="decimal"
                        autocomplete="off"
                        :class="touchInput"
                        @blur="touched[k] = true"
                    />
                </template>
            </FormField>
        </div>

        <p v-if="bmiValue !== null" class="text-sm text-muted-foreground">
            Calculated BMI: <span class="font-semibold tabular-nums text-foreground">{{ bmiValue }}</span> kg/m²
        </p>

        <p v-if="warningCount && !hasErrors" class="text-sm text-muted-foreground">
            {{ warningCount }} reading{{ warningCount > 1 ? 's are' : ' is' }} outside the usual adult range. You can still save after re-checking.
        </p>

        <div class="flex flex-wrap items-center gap-3">
            <Button type="submit" :class="touchButton" :disabled="busy">{{ busy ? 'Saving…' : 'Save vitals' }}</Button>
            <p v-if="submitted && !validation.hasAnyValue" class="text-sm font-medium text-destructive" role="alert">Enter at least one reading.</p>
            <p v-else-if="submitted && hasErrors" class="text-sm font-medium text-destructive" role="alert">
                Fix the highlighted readings before saving.
            </p>
        </div>
    </form>
</template>
