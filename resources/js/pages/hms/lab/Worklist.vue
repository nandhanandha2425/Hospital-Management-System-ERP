<script setup lang="ts">
import StatusPill from '@/components/hms/StatusPill.vue';
import { jsonRequest } from '@/components/hms/consultation/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
const stages = { ordered: 'Awaiting collection', collected: 'Awaiting receipt', received: 'Awaiting result entry', entered: 'Awaiting approval' };
type Item = {
    id: number;
    test: string;
    specimen: string | null;
    priority: string;
    name?: string;
    uhid: string;
    age: number | null;
    sex: string;
    accession_no: string | null;
};
defineProps<{ groups: Partial<Record<keyof typeof stages, Item[]>>; canCollect: boolean; canReceive: boolean }>();
const reasons = ref<Record<number, string>>({});
const busy = ref(false),
    notice = ref('');
async function act(item: Item, action: 'collect' | 'receive' | 'reject') {
    if (busy.value) return;
    busy.value = true;
    try {
        const response = await jsonRequest(
            'POST',
            '/lab/items/' + item.id + '/' + action,
            action === 'reject' ? { reason: reasons.value[item.id] } : {},
        );
        notice.value = response.ok ? 'Worklist updated.' : (response.data?.message ?? 'Could not update the sample.');
        if (response.ok) delete reasons.value[item.id];
        router.reload({
            only: ['groups'],
            onFinish: () => {
                busy.value = false;
            },
        });
    } catch {
        notice.value = 'Connection failed. Refresh the worklist to check the sample.';
        busy.value = false;
    }
}
</script>
<template>
    <HmsPage title="Lab worklist" :notice="notice">
        <section v-for="(label, stage) in stages" :key="stage" class="rounded-lg border bg-card p-4">
            <h2 class="font-semibold">{{ label }} ({{ groups[stage]?.length ?? 0 }})</h2>
            <p v-if="!groups[stage]?.length" class="mt-2 text-sm text-muted-foreground">No items waiting.</p>
            <div v-for="item in groups[stage]" :key="item.id" class="flex flex-wrap items-center justify-between gap-4 border-t py-3">
                <div>
                    <strong>{{ item.test }}</strong> · {{ item.specimen ?? 'Specimen unspecified' }}
                    <StatusPill v-if="item.priority === 'urgent'" tone="warning">Urgent</StatusPill>
                    <p class="text-sm">{{ item.name }} {{ item.uhid }} · {{ item.age ?? 'Unknown age' }} · {{ item.sex }}</p>
                    <p v-if="item.accession_no" class="font-mono text-sm">{{ item.accession_no }}</p>
                </div>
                <Button v-if="stage === 'ordered' && canCollect" :disabled="busy" @click="act(item, 'collect')">Collect</Button>
                <div v-if="stage === 'collected' && canReceive" class="flex flex-wrap gap-2">
                    <Button :disabled="busy" @click="act(item, 'receive')">Receive</Button>
                    <Input
                        v-model="reasons[item.id]"
                        class="w-52"
                        maxlength="255"
                        :aria-label="'Rejection reason for ' + item.test"
                        placeholder="Rejection reason"
                    />
                    <Button variant="outline" :disabled="busy || !reasons[item.id]?.trim()" @click="act(item, 'reject')">Reject</Button>
                </div>
            </div>
        </section></HmsPage
    >
</template>
