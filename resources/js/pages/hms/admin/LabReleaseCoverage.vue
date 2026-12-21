<script setup lang="ts">
import { formatDate, formatTime } from '@/components/hms/format';
import FormField from '@/components/hms/FormField.vue';
import { selectClass } from '@/components/hms/styles';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import HmsPage from '@/layouts/hms/HmsPage.vue';
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

interface CoverageOrder {
    id: string;
    branch: string;
    uhid: string | null;
    ordered_by: string | null;
    covering_doctor: string | null;
    coverage_until: string | null;
    active: boolean;
    update_url: string;
    doctors: Array<{ id: string; name: string }>;
}

const props = defineProps<{ order_id: string; notice: string | null; orders: CoverageOrder[] }>();
const orderNo = ref(props.order_id);
const selections = ref<Record<string, string>>({});
const error = ref('');
const busy = ref(false);

function search(id: string) {
    router.get(route('lab.results.coverage.index'), id ? { order_id: id } : {}, { replace: true });
}

function change(order: CoverageOrder, revoke = false) {
    error.value = '';
    router.visit(order.update_url, {
        method: revoke ? 'delete' : 'put',
        data: revoke ? {} : { doctor_id: selections.value[order.id] },
        preserveState: true,
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onError: (errors) => (error.value = Object.values(errors).join(' ')),
        onSuccess: () => delete selections.value[order.id],
        onFinish: () => (busy.value = false),
    });
}
</script>

<template>
    <HmsPage
        title="Lab release coverage"
        description="Assign a doctor to release approved results for one order. Coverage lasts 24 hours and can be revoked at any time."
        :notice="notice"
    >
        <form class="flex flex-wrap items-end gap-3" @submit.prevent="search(orderNo)">
            <FormField id="coverage-order-number" label="Lab order number">
                <template #default="{ id, aria }">
                    <Input :id="id" v-model="orderNo" v-bind="aria" type="number" min="1" class="h-11" />
                </template>
            </FormField>
            <Button class="h-11" type="submit">Find order</Button>
            <Button v-if="order_id" class="h-11" type="button" variant="outline" @click="search('')">Show pending orders</Button>
        </form>
        <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
        <p v-if="!orders.length" class="rounded-md border border-dashed p-4 text-muted-foreground">
            {{ order_id ? 'No matching order in your branches.' : 'No orders awaiting release or currently covered.' }}
        </p>
        <Card v-for="order in orders" :key="order.id">
            <CardHeader>
                <CardTitle>Lab order #{{ order.id }}</CardTitle>
                <p class="text-sm text-muted-foreground">
                    {{ order.branch }} · {{ order.uhid ?? 'UHID unavailable' }} · Ordered by {{ order.ordered_by ?? 'Staff' }}
                </p>
            </CardHeader>
            <CardContent class="grid gap-3">
                <p v-if="order.covering_doctor && order.coverage_until" class="text-sm">
                    {{ order.covering_doctor }} · {{ order.active ? 'Coverage ends' : 'Coverage expired' }} {{ formatDate(order.coverage_until) }} at
                    {{ formatTime(order.coverage_until) }}
                </p>
                <form class="flex flex-wrap items-end gap-3" @submit.prevent="change(order)">
                    <FormField :id="'coverage-doctor-' + order.id" label="Covering doctor">
                        <template #default="{ id, aria }">
                            <select :id="id" v-model="selections[order.id]" v-bind="aria" :class="[selectClass, 'h-11']" required>
                                <option :value="undefined" disabled>{{ order.doctors.length ? 'Choose a doctor' : 'No eligible doctors' }}</option>
                                <option v-for="doctor in order.doctors" :key="doctor.id" :value="doctor.id">{{ doctor.name }}</option>
                            </select>
                        </template>
                    </FormField>
                    <Button type="submit" class="h-11" :disabled="busy || !selections[order.id]">
                        {{ order.active ? 'Update coverage' : 'Assign coverage' }}
                    </Button>
                    <Button v-if="order.active" type="button" variant="outline" class="h-11" :disabled="busy" @click="change(order, true)">
                        Revoke coverage
                    </Button>
                </form>
            </CardContent>
        </Card>
    </HmsPage>
</template>
