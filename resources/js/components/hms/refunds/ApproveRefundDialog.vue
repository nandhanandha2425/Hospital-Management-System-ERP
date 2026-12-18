<script setup lang="ts">
import FormField from '@/components/hms/FormField.vue';
import { formatRupees, refundMethodLabel } from '@/components/hms/refundMoney';
import { selectClass, textareaClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { computed, ref, watch } from 'vue';
import type { ApproveDecision } from './types';

/**
 * Second-person approval of a refund: records HOW the money went back (required) and an optional note.
 * The server re-checks that the approver is not the requester; this dialog is only the form.
 */
const props = defineProps<{ open: boolean; amountPaise: number; requestedBy: string | null; reason: string }>();
const emit = defineEmits<{
    (e: 'update:open', value: boolean): void;
    (e: 'confirm', decision: ApproveDecision): void;
}>();

const method = ref('');
const note = ref('');
const touched = ref(false);
const uid = `approve-${Math.random().toString(36).slice(2, 8)}`;

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            method.value = '';
            note.value = '';
            touched.value = false;
        }
    },
);

const methodError = computed(() => (touched.value && !method.value ? 'Choose how the money was returned.' : null));

function confirm() {
    touched.value = true;
    if (!method.value) return;
    emit('confirm', { refund_method: method.value, decision_note: note.value.trim() || null });
    emit('update:open', false);
}
</script>

<template>
    <Dialog :open="open" @update:open="emit('update:open', $event)">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>Approve refund of {{ formatRupees(amountPaise) }}</DialogTitle>
                <DialogDescription>
                    Requested by {{ requestedBy ?? 'unknown' }}: “{{ reason }}”. Approve only after the money has been returned to the patient.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-3" @submit.prevent="confirm">
                <FormField :id="`${uid}-method`" label="Refunded by" required :error="methodError">
                    <template #default="{ id, aria }">
                        <select :id="id" v-model="method" v-bind="aria" :class="selectClass" @blur="touched = true">
                            <option value="" disabled>Choose a method</option>
                            <option v-for="(label, value) in refundMethodLabel" :key="value" :value="value">{{ label }}</option>
                        </select>
                    </template>
                </FormField>
                <FormField :id="`${uid}-note`" label="Note (optional)" hint="Saved in the audit log with your name and the time.">
                    <template #default="{ id, aria }">
                        <textarea :id="id" v-model="note" v-bind="aria" rows="2" maxlength="255" :class="textareaClass" />
                    </template>
                </FormField>

                <DialogFooter class="gap-2 sm:gap-0">
                    <Button type="button" variant="outline" @click="emit('update:open', false)">Cancel</Button>
                    <Button type="submit">Approve refund</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
