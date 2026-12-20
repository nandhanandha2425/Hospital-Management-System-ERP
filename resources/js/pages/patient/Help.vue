<script setup lang="ts">
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalPageProps } from '@/types/patient';
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Phone } from 'lucide-vue-next';
import { computed } from 'vue';

defineProps<{ signed_in: boolean }>();
const page = usePage<PortalPageProps>();
const portal = computed(() => page.props.portal);

const answers = [
    {
        q: 'I did not get the SMS code',
        a: 'Check that the number is right and your phone has signal. You can ask for a new code after a minute. If it still does not come, call us.',
    },
    {
        q: 'It says Reception is confirming my details',
        a: 'You may already have a record with us. To keep your records private, Reception checks it is really you before linking it. This usually takes one working day. You can call us to speed it up.',
    },
    {
        q: 'How do I cancel or change an appointment?',
        a: 'Please call Reception. Online cancellation is coming later.',
    },
    {
        q: 'Can I book for my child or a family member?',
        a: 'Not online yet. Each adult signs up with their own mobile number. Please book for children at Reception.',
    },
    {
        q: 'My family shares one mobile number',
        a: 'Each mobile number has one online account. If someone in your family already signed up with this number, signing in opens their account, not yours. Please sign up with your own mobile number, or book at Reception.',
    },
    {
        q: 'When do I get my queue token?',
        a: 'Reception gives you your token when you arrive for your appointment.',
    },
    {
        q: 'Why can I not see a report?',
        a: 'Lab reports appear after the lab has checked them and your doctor has reviewed and released them. Prescriptions appear after your doctor signs them. If you need a report sooner, please ask your doctor or Reception.',
    },
    {
        q: 'Why does a test say "Being updated"?',
        a: 'The lab is checking that result again. Until your doctor shares the new result, the earlier value is hidden and the report cannot be printed. The new value then shows as "Corrected result", with the date and time the earlier result was shared.',
    },
];
</script>

<template>
    <PatientLayout title="Need help?" :nav="signed_in">
        <Link
            :href="signed_in ? '/patient' : '/patient/sign-in'"
            class="mb-4 inline-flex min-h-11 items-center gap-2 text-base font-semibold text-primary underline"
        >
            <ArrowLeft class="size-5" aria-hidden="true" />
            {{ signed_in ? 'Back to my dashboard' : 'Back to sign in' }}
        </Link>

        <h1 class="text-2xl font-semibold">Need help?</h1>
        <div class="mt-4 rounded-xl border-2 border-primary/40 bg-secondary/50 p-4">
            <p class="text-base">Call the hospital help desk</p>
            <a :href="`tel:${portal?.help_phone}`" class="mt-1 inline-flex min-h-12 items-center gap-2 text-2xl font-bold text-primary">
                <Phone class="size-6" aria-hidden="true" />
                {{ portal?.help_phone }}
            </a>
            <p class="text-sm text-muted-foreground">{{ portal?.help_hours }}</p>
            <p class="mt-2 text-base">Or visit Reception at your hospital branch.</p>
        </div>

        <h2 class="mt-8 text-lg font-semibold">Questions and answers</h2>
        <div class="mt-3 grid gap-3">
            <details v-for="item in answers" :key="item.q" class="group rounded-xl border border-border bg-card">
                <summary class="flex min-h-14 cursor-pointer list-none items-center px-4 text-base font-semibold">
                    {{ item.q }}
                </summary>
                <p class="px-4 pb-4 text-base text-muted-foreground">{{ item.a }}</p>
            </details>
        </div>
    </PatientLayout>
</template>
