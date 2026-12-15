<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { computed, ref, watch } from 'vue';
import FormField from './FormField.vue';
import { textareaClass } from './styles';

/**
 * Modal that REQUIRES a free-text reason before the confirm button enables.
 * Used for duplicate-patient overrides and queue reordering (both audited server-side).
 */
const props = withDefaults(
    defineProps<{
        open: boolean;
        title: string;
        description: string;
        confirmLabel: string;
        reasonLabel?: string;
        minLength?: number;
        suggestions?: string[];
        destructive?: boolean;
    }>(),
    { reasonLabel: 'Reason', minLength: 8, suggestions: () => [] },
);

const emit = defineEmits<{
    (e: 'update:open', value: boolean): void;
    (e: 'confirm', reason: string): void;
}>();

const reason = ref('');
const touched = ref(false);
const uid = `reason-${Math.random().toString(36).slice(2, 8)}`;

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            reason.value = '';
            touched.value = false;
        }
    },
);

const trimmed = computed(() => reason.value.trim());
const valid = computed(() => trimmed.value.length >= props.minLength);
const error = computed(() => (touched.value && !valid.value ? `Enter a reason of at least ${props.minLength} characters.` : null));

function confirm() {
    touched.value = true;
    if (!valid.value) return;
    emit('confirm', trimmed.value);
    emit('update:open', false);
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>{{ description }}</DialogDescription>
            </DialogHeader>

            <form class="grid gap-3" @submit.prevent="confirm">
                <FormField
                    :id="uid"
                    :label="reasonLabel"
                    required
                    :error="error"
                    hint="This reason is saved in the audit log with your name and the time."
                >
                    <template #default="{ id, aria }">
                        <textarea
                            :id="id"
                            v-model="reason"
                            v-bind="aria"
                            rows="3"
                            :class="textareaClass"
                            @blur="touched = true"
                            @keydown.ctrl.enter.prevent="confirm"
                        />
                    </template>
                </FormField>

                <div v-if="suggestions.length" class="flex flex-wrap gap-2" role="group" aria-label="Common reasons">
                    <Button v-for="s in suggestions" :key="s" type="button" variant="outline" size="sm" class="h-8" @click="reason = s">{{
                        s
                    }}</Button>
                </div>

                <DialogFooter class="gap-2 sm:gap-0">
                    <Button type="button" variant="outline" @click="emit('update:open', false)">Cancel</Button>
                    <Button type="submit" :variant="destructive ? 'destructive' : 'default'" :disabled="!valid" :aria-disabled="!valid">
                        {{ confirmLabel }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
