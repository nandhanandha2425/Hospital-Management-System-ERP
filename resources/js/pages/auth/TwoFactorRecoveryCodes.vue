<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{ codes: string[] }>();

const saved = ref(false);
const text = computed(() => props.codes.join('\n'));

function download() {
    const url = URL.createObjectURL(new Blob([`Hospital ERP recovery codes\n\n${text.value}\n`], { type: 'text/plain' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = 'hospital-erp-recovery-codes.txt';
    a.click();
    URL.revokeObjectURL(url);
}
</script>

<template>
    <AuthLayout title="Two-factor is on" description="Save these recovery codes now. Each works once, and they will not be shown again.">
        <Head title="Recovery codes" />

        <ul class="mb-4 grid grid-cols-2 gap-2 rounded-md border p-4 font-mono text-sm" aria-label="Recovery codes">
            <li v-for="code in codes" :key="code" class="select-all">{{ code }}</li>
        </ul>

        <p class="mb-4 text-sm text-muted-foreground">
            Use one if you lose your phone. Keep them somewhere safe and private, not on a shared computer.
        </p>

        <div class="mb-6 flex gap-2">
            <Button type="button" variant="outline" class="flex-1" @click="download">Download</Button>
        </div>

        <label class="mb-4 flex items-start gap-2 text-sm">
            <input v-model="saved" type="checkbox" class="mt-1" />
            I have saved my recovery codes.
        </label>

        <Button as="a" :href="route('home.redirect')" class="w-full" :class="{ 'pointer-events-none opacity-50': !saved }" :aria-disabled="!saved">
            Continue
        </Button>
    </AuthLayout>
</template>
