<script setup lang="ts">
import { formatPaise } from '@/components/hms/pharmacyMoney';
import { Button } from '@/components/ui/button';
import { Head, Link } from '@inertiajs/vue3';
defineProps<{
    dispensing: {
        id: number;
        branch: string;
        prescription_id: number;
        dispensed_at: string;
        dispensed_by: string;
        doctor: string;
        patient: { name: string; uhid: string; age: string; sex: string };
        total_paise: number;
    };
    lines: {
        id: number;
        medicine: string;
        form: string | null;
        prescribed_as: string;
        dose: string;
        frequency: string;
        route: string | null;
        duration_days: number;
        instructions: string | null;
        batch_no: string;
        expiry_date: string;
        quantity: number;
        unit_price_paise: number;
        line_total_paise: number;
    }[];
}>();
function printSlip() {
    window.print();
}
</script>
<template>
    <Head title="Dispensing slip" />
    <main class="mx-auto max-w-4xl space-y-5 p-6">
        <nav class="flex items-center justify-between print:hidden">
            <Link class="underline" href="/pharmacy/queue">Dispense queue</Link><Button @click="printSlip">Print slip</Button>
        </nav>
        <header>
            <p>{{ dispensing.branch }}</p>
            <h1 class="text-2xl font-semibold">Dispensing slip #{{ dispensing.id }}</h1>
            <p>
                Prescription #{{ dispensing.prescription_id }} ·
                {{ new Date(dispensing.dispensed_at).toLocaleString('en-IN', { timeZone: 'Asia/Kolkata' }) }} IST
            </p>
        </header>
        <p>
            <strong>{{ dispensing.patient.name }} · {{ dispensing.patient.uhid }}</strong
            ><br />{{ dispensing.patient.age }} · {{ dispensing.patient.sex }}<br />Prescriber: {{ dispensing.doctor }} · Dispensed by:
            {{ dispensing.dispensed_by }}
        </p>
        <table class="w-full text-left text-sm">
            <thead>
                <tr>
                    <th>Medicine and directions</th>
                    <th>Batch / expiry</th>
                    <th>Units</th>
                    <th>Unit price</th>
                    <th>Amount</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="line in lines" :key="line.id" class="break-inside-avoid border-t align-top">
                    <td class="py-2">
                        <strong>{{ line.medicine }} {{ line.form }}</strong
                        ><br />Prescribed as {{ line.prescribed_as }}<br />{{ line.dose }} · {{ line.frequency }} · {{ line.duration_days }} days ·
                        {{ line.route }}<br />{{ line.instructions }}
                    </td>
                    <td>{{ line.batch_no }}<br />{{ line.expiry_date }}</td>
                    <td>{{ line.quantity }}</td>
                    <td>{{ formatPaise(line.unit_price_paise) }}</td>
                    <td>{{ formatPaise(line.line_total_paise) }}</td>
                </tr>
            </tbody>
        </table>
        <p class="text-right font-semibold">Total value {{ formatPaise(dispensing.total_paise) }}</p>
    </main>
</template>
