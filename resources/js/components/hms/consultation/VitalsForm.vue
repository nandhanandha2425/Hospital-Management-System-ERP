<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { VitalsRecord } from '@/types/hms';
import { computed, reactive, ref, watch } from 'vue';
import FormField from '../FormField.vue';
import { touchButton, touchInput } from '../styles';
import { bmi, parseVital, validateVitals, VITAL_RANGES, type VitalKey } from '../vitals';

/**
 * Vitals entry and correction form. Uses the shared input ranges and shows server errors inline.
 * Usual-range warnings are advisory.
 */
const props = defineProps<{
    formId: string;
    /** Prefill (correction). */
    initial?: VitalsRecord | null;
    busy?: boolean;
    submitLabel?: string;
    serverErrors?: Partial<Record<VitalKey | 'vitals', string>>;
}>();

const emit = defineEmits<{ (e: 'submit', payload: Record<VitalKey, number | null>): void; (e: 'cancel'): void }>();

const order: VitalKey[] = ['systolic', 'diastolic', 'pulse', 'temperature_c', 'spo2', 'weight_kg', 'height_cm'];

const toText = (v: number | null | undefined) => (v === null || v === undefined ? '' : String(v));
const fromRecord = (r?: VitalsRecord | null): Record<VitalKey, string> => ({
    systolic: toText(r?.systolic),
    diastolic: toText(r?.diastolic),
    pulse: toText(r?.pulse),
    temperature_c: toText(r?.temperature_c),
    weight_kg: toText(r?.weight_kg),
    height_cm: toText(r?.height_cm),
    spo2: toText(r?.spo2),
});

const values = reactive<Record<VitalKey, string>>(fromRecord(props.initial));
const submitted = ref(false);
const touched = reactive<Partial<Record<VitalKey, boolean>>>({});

watch(
    () => [props.formId, props.initial?.id],
    () => {
        Object.assign(values, fromRecord(props.initial));
        Object.keys(touched).forEach((k) => delete touched[k as VitalKey]);
        submitted.value = false;
    },
);

const validation = computed(() => validateVitals(values));

const showError = (k: VitalKey) => (submitted.value || touched[k] ? validation.value.errors[k] : undefined) ?? props.serverErrors?.[k] ?? null;
const showWarning = (k: VitalKey) => (validation.value.errors[k] ? null : (validation.value.warnings[k] ?? null));
const hasErrors = computed(() => Object.keys(validation.value.errors).length > 0);
const warningCount = computed(() => Object.keys(validation.value.warnings).length);
const bmiValue = computed(() => {
    const w = parseVital(values.weight_kg);
    const h = parseVital(values.height_cm);
    return w && h && !Number.isNaN(w) && !Number.isNaN(h) ? bmi(w, h) : null;
});

function submit() {
    submitted.value = true;
    if (!validation.value.hasAnyValue) return void document.getElementById(`${props.formId}-systolic`)?.focus();
    if (hasErrors.value) {
        const first = order.find((k) => validation.value.errors[k]);
        return void (first && document.getElementById(`${props.formId}-${first}`)?.focus());
    }
    const n = (k: VitalKey) => {
        const parsed = parseVital(values[k]);
        return parsed === null || Number.isNaN(parsed) ? null : parsed;
    };
    emit('submit', Object.fromEntries(order.map((k) => [k, n(k)])) as Record<VitalKey, number | null>);
}

const fieldLabel = (k: VitalKey) => `${VITAL_RANGES[k].label} (${VITAL_RANGES[k].unit})`;
const rangeHint = (k: VitalKey) => `Accepts ${VITAL_RANGES[k].hardMin} to ${VITAL_RANGES[k].hardMax}`;
</script>

<template>
    <form novalidate class="grid gap-4" @submit.prevent="submit">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <FormField
                v-for="k in order"
                :id="`${formId}-${k}`"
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
            <Button type="submit" :class="touchButton" :disabled="busy">{{ busy ? 'Saving…' : (submitLabel ?? 'Save vitals') }}</Button>
            <Button v-if="initial" type="button" variant="outline" :class="touchButton" :disabled="busy" @click="emit('cancel')">Cancel</Button>
            <p v-if="(submitted && !validation.hasAnyValue) || serverErrors?.vitals" class="text-sm font-medium text-destructive" role="alert">
                {{ serverErrors?.vitals ?? 'Enter at least one reading.' }}
            </p>
            <p v-else-if="submitted && hasErrors" class="text-sm font-medium text-destructive" role="alert">
                Fix the highlighted readings before saving.
            </p>
        </div>
    </form>
</template>
