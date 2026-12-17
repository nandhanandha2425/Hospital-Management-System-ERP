<script setup lang="ts">
import { formatTime } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import type { EntryItem } from '@/components/hms/labResults/types';
import StatusPill from '@/components/hms/StatusPill.vue';
import { textareaClass, touchButton, touchInput } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router } from '@inertiajs/vue3';
import { RotateCcw } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

/**
 * Technician bench: one form per received sample. The server computes the flag from the catalogue,
 * so nothing typed here can mark a result normal. Saving sends the result to a SECOND person for approval.
 */
const props = defineProps<{ items: EntryItem[]; generated_at: string; breadcrumbs?: Array<{ title: string; href: string }> }>();

const forms = reactive<Record<string, { value: string; comment: string }>>({});
const errors = reactive<Record<string, Record<string, string>>>({});
const busyId = ref<string | null>(null);
const notice = ref<string | null>(null);

const form = (id: string) => forms[id];

// One form per item; keep what was typed for items still listed after a reload.
watch(
    () => props.items,
    (items) => {
        for (const item of items) forms[item.item_id] ??= { value: '', comment: '' };
    },
    { immediate: true },
);

function save(item: EntryItem) {
    const f = form(item.item_id);
    errors[item.item_id] = {};
    if (!f.value.trim()) {
        errors[item.item_id] = { value: 'Enter a result.' };
        return;
    }
    router.post(
        item.store_url,
        { value: f.value.trim(), comment: f.comment.trim() || null },
        {
            preserveScroll: true,
            onStart: () => (busyId.value = item.item_id),
            onFinish: () => (busyId.value = null),
            onSuccess: () => {
                forms[item.item_id] = { value: '', comment: '' };
                notice.value = `${item.test_name} (${item.accession_no ?? 'no accession'}) saved and sent for approval.`;
            },
            onError: (e) => (errors[item.item_id] = e),
        },
    );
}
</script>

<template>
    <HmsPage
        title="Result entry"
        description="Samples received and waiting for a result. Another senior technician approves each result."
        :breadcrumbs="props.breadcrumbs"
        :notice="notice"
    >
        <p v-if="!props.items.length" class="rounded-md border p-6 text-center text-muted-foreground">No samples are waiting for a result.</p>

        <div class="grid gap-4 lg:grid-cols-2">
            <Card v-for="item in props.items" :key="item.item_id">
                <CardHeader>
                    <CardTitle class="flex flex-wrap items-center gap-2 text-base">
                        {{ item.test_name }}
                        <span class="font-mono text-sm text-muted-foreground">{{ item.accession_no }}</span>
                        <StatusPill v-if="item.priority === 'urgent'" tone="danger">Urgent</StatusPill>
                    </CardTitle>
                    <CardDescription>
                        {{ item.patient.uhid }} · {{ item.patient.full_name }} · {{ item.patient.age_label }}
                        <template v-if="item.received_at"> · received {{ formatTime(item.received_at) }}</template>
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <div
                        v-if="item.returned"
                        class="mb-3 rounded-md border border-amber-400 bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-950 dark:text-amber-100"
                    >
                        <p class="flex items-center gap-1 font-semibold"><RotateCcw class="size-4" aria-hidden="true" /> Returned for correction</p>
                        <p>Previous entry (v{{ item.returned.version }}): {{ item.returned.value }}</p>
                        <p>Reason from {{ item.returned.returned_by }}: {{ item.returned.reason }}</p>
                    </div>

                    <form class="grid gap-3" @submit.prevent="save(item)">
                        <FormField
                            :id="`value-${item.item_id}`"
                            :label="`Result${item.test?.unit ? ` (${item.test.unit})` : ''}`"
                            required
                            :hint="item.test?.ref_range ? `Reference: ${item.test.ref_range}` : undefined"
                            :error="errors[item.item_id]?.value ?? errors[item.item_id]?.conflict ?? null"
                        >
                            <template #default="{ id, aria }">
                                <Input
                                    :id="id"
                                    v-model="form(item.item_id).value"
                                    v-bind="aria"
                                    :inputmode="item.test?.is_numeric ? 'decimal' : 'text'"
                                    autocomplete="off"
                                    :class="touchInput"
                                />
                            </template>
                        </FormField>
                        <FormField :id="`comment-${item.item_id}`" label="Comment (optional)" :error="errors[item.item_id]?.comment ?? null">
                            <template #default="{ id, aria }">
                                <textarea :id="id" v-model="form(item.item_id).comment" v-bind="aria" rows="2" :class="textareaClass" />
                            </template>
                        </FormField>
                        <div>
                            <Button type="submit" :class="touchButton" :disabled="busyId === item.item_id">Save for approval</Button>
                        </div>
                    </form>
                </CardContent>
            </Card>
        </div>
    </HmsPage>
</template>
