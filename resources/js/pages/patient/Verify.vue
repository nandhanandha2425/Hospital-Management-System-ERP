<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PatientLayout from '@/layouts/PatientLayout.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { ExternalLink, LoaderCircle } from 'lucide-vue-next';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps<{ mobile_masked: string; resend_in: number; code_minutes: number; test_outbox_url: string | null }>();

const form = useForm({ code: '' });
const resend = useForm({});
const wait = ref(props.resend_in);
let timer: number | undefined;

function tick() {
    window.clearInterval(timer);
    if (wait.value <= 0) return;
    timer = window.setInterval(() => {
        wait.value = Math.max(0, wait.value - 1);
        if (wait.value === 0) window.clearInterval(timer);
    }, 1000);
}

onMounted(tick);
onBeforeUnmount(() => window.clearInterval(timer));
watch(
    () => props.resend_in,
    (value) => {
        wait.value = value;
        tick();
    },
);

function submit() {
    form.post('/patient/sign-in/code', { preserveScroll: true, onError: () => form.reset('code') });
}

function sendAgain() {
    resend.post('/patient/sign-in/code/resend', { preserveScroll: true });
}
</script>

<template>
    <PatientLayout title="Enter your code" :nav="false">
        <div class="mx-auto max-w-md">
            <h1 class="text-2xl font-semibold">Enter the code</h1>
            <p class="mt-2 text-base text-muted-foreground">
                We sent a 6-digit code by SMS to <span class="font-semibold text-foreground">{{ mobile_masked }}</span
                >. It works for {{ code_minutes }} minutes.
            </p>

            <a
                v-if="test_outbox_url"
                :href="test_outbox_url"
                target="_blank"
                rel="noopener"
                class="mt-4 inline-flex min-h-11 items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 text-base font-semibold text-amber-950"
            >
                <ExternalLink class="size-4" aria-hidden="true" />
                Test mode: open the test SMS inbox
            </a>

            <form class="mt-6 grid gap-5" novalidate @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="code" class="text-base">6-digit code</Label>
                    <Input
                        id="code"
                        v-model="form.code"
                        type="text"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        maxlength="6"
                        placeholder="123456"
                        class="h-14 text-center text-2xl tracking-[0.5em] md:text-2xl"
                        :aria-invalid="Boolean(form.errors.code)"
                        autofocus
                    />
                    <InputError :message="form.errors.code" />
                </div>

                <Button type="submit" class="h-12 w-full text-lg" :disabled="form.processing">
                    <LoaderCircle v-if="form.processing" class="animate-spin" />
                    Continue
                </Button>
            </form>

            <div class="mt-6 grid gap-3">
                <Button variant="outline" class="h-12 w-full text-base" :disabled="wait > 0 || resend.processing" @click="sendAgain">
                    {{ wait > 0 ? `Send a new code in ${wait} s` : 'Send a new code' }}
                </Button>
                <Link href="/patient/sign-in" class="inline-flex min-h-11 items-center justify-center text-base font-semibold text-primary underline">
                    Use a different mobile number
                </Link>
            </div>
        </div>
    </PatientLayout>
</template>
