<script setup lang="ts">
import { formatDate, formatTime } from '@/components/hms/format';
import type { ClinicianLabItem } from '@/components/hms/labResults/types';
import StatusPill from '@/components/hms/StatusPill.vue';
import { touchButton } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { router } from '@inertiajs/vue3';
import { AlertOctagon, EyeOff, Send, UserCheck } from 'lucide-vue-next';
import { ref } from 'vue';

/**
 * Release one approved result to the patient's online account (docs/lab-results.md).
 * Approval by the lab shows a result to doctors only; the patient sees it after this step.
 * The button shows for the treating or covering doctor (`can_release`); the server re-checks everything.
 * `@released` is a callback prop, not an emitted event: on the doctor's list the released row moves
 * to another section, which unmounts this component before the visit's success callback runs.
 */
const props = defineProps<{ item: ClinicianLabItem; patientName?: string; onReleased?: () => void }>();

const open = ref(false);
const busy = ref(false);
const error = ref<string | null>(null);

const when = (iso: string | null) => (iso ? `${formatDate(iso)}, ${formatTime(iso)}` : '');

function release() {
    if (!props.item.release_url) return;
    error.value = null;
    open.value = false;
    router.post(
        props.item.release_url,
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
            onSuccess: () => props.onReleased?.(),
            onError: (errors) => (error.value = errors.conflict ?? Object.values(errors)[0] ?? 'The result could not be released. Try again.'),
        },
    );
}
</script>

<template>
    <div class="grid gap-2">
        <p v-if="item.released" class="flex flex-wrap items-center gap-2 text-sm">
            <StatusPill tone="success" :icon="UserCheck">Released to patient</StatusPill>
            <span class="text-muted-foreground">by {{ item.result.released_by }} on {{ when(item.result.released_at) }}</span>
        </p>

        <template v-else>
            <p class="flex flex-wrap items-center gap-2 text-sm">
                <StatusPill tone="neutral" :icon="EyeOff">Not visible to the patient</StatusPill>
                <span v-if="item.correction_pending" class="text-muted-foreground">
                    The lab is correcting this result. You can release it after the correction is approved.
                </span>
                <span v-else-if="!item.can_release" class="text-muted-foreground"
                    >The treating doctor or an assigned covering doctor can release it.</span
                >
            </p>
            <div v-if="item.can_release">
                <Button type="button" :class="touchButton" :disabled="busy" @click="open = true">
                    <Send aria-hidden="true" />
                    {{ busy ? 'Releasing…' : 'Release to patient' }}
                </Button>
            </div>
        </template>

        <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>

        <Dialog :open="open" @update:open="open = $event">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Release this result to the patient?</DialogTitle>
                    <DialogDescription>
                        {{ item.test_name }}<template v-if="patientName"> for {{ patientName }}</template> will appear in the patient's online
                        account, where they can view and download it. A release cannot be undone.
                    </DialogDescription>
                </DialogHeader>

                <p
                    v-if="item.result.critical"
                    role="alert"
                    class="flex items-start gap-2 rounded-md border-2 border-red-500 bg-red-50 p-3 text-sm font-semibold text-red-900 dark:bg-red-950 dark:text-red-100"
                >
                    <AlertOctagon class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    This is a critical result. Make sure the patient has been told and knows what to do before you release it.
                </p>

                <DialogFooter class="gap-2 sm:gap-0">
                    <Button type="button" variant="outline" :class="touchButton" @click="open = false">Cancel</Button>
                    <Button type="button" :class="touchButton" @click="release">Release to patient</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
