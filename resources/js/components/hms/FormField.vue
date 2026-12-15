<script setup lang="ts">
import { Label } from '@/components/ui/label';
import { AlertTriangle } from 'lucide-vue-next';
import { computed } from 'vue';

/**
 * Label + control + hint + error. The control is passed in the default slot with the ids it must use:
 *   <FormField id="x" label="Name" required :error="..."><Input :id="id" v-bind="aria" /></FormField>
 */
const props = defineProps<{
    id: string;
    label: string;
    required?: boolean;
    hint?: string;
    error?: string | null;
    /** Advisory text (does not block saving). Shown with a warning icon, not by colour alone. */
    warning?: string | null;
}>();

const hintId = computed(() => `${props.id}-hint`);
const errorId = computed(() => `${props.id}-error`);
const warningId = computed(() => `${props.id}-warning`);
const describedBy = computed(
    () =>
        [props.hint ? hintId.value : null, props.warning ? warningId.value : null, props.error ? errorId.value : null].filter(Boolean).join(' ') ||
        undefined,
);
const aria = computed(() => ({
    'aria-describedby': describedBy.value,
    'aria-invalid': props.error ? true : undefined,
    'aria-required': props.required || undefined,
}));
</script>

<template>
    <div class="grid gap-1.5">
        <Label :for="id">
            {{ label }}
            <span v-if="required" class="text-destructive" aria-hidden="true">*</span>
            <span v-if="required" class="sr-only">(required)</span>
        </Label>
        <slot :id="id" :aria="aria" />
        <p v-if="hint" :id="hintId" class="text-xs text-muted-foreground">{{ hint }}</p>
        <p v-if="warning" :id="warningId" class="flex items-start gap-1 text-sm font-medium text-amber-800 dark:text-amber-300">
            <AlertTriangle class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span>{{ warning }}</span>
        </p>
        <p v-if="error" :id="errorId" class="text-sm font-medium text-destructive">{{ error }}</p>
    </div>
</template>
