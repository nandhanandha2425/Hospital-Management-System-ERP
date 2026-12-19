<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{ status: number }>();

const page = usePage<{ auth?: { user?: unknown } }>();
const signedIn = computed(() => Boolean(page.props.auth?.user));

// Plain words for staff. Nothing here depends on what went wrong, so no patient or record details can leak.
const messages: Record<number, { title: string; body: string }> = {
    403: {
        title: 'You do not have access to this page',
        body: 'Your role is not allowed to open it. If you need it for your work, ask your hospital administrator.',
    },
    404: {
        title: 'This page was not found',
        body: 'The link may be old or mistyped. Go back to your dashboard and start from the menu.',
    },
    419: {
        title: 'Your session has expired',
        body: 'For safety you are signed out after a period of inactivity. Log in again and repeat the step. Anything you had not saved was not kept.',
    },
    500: {
        title: 'Something went wrong on our side',
        body: 'Nothing you entered was lost if it was already saved. Try again in a moment, and tell your administrator if it keeps happening.',
    },
    503: {
        title: 'The system is being updated',
        body: 'It will be back shortly. Please try again in a few minutes.',
    },
};

const message = computed(() => messages[props.status] ?? messages[500]);
const needsLogin = computed(() => props.status === 419 || !signedIn.value);
</script>

<template>
    <Head :title="message.title" />
    <main class="flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6 text-center" data-testid="error-page">
        <p class="text-sm font-medium uppercase tracking-widest text-muted-foreground">Error {{ status }}</p>
        <h1 class="max-w-xl text-2xl font-semibold md:text-3xl">{{ message.title }}</h1>
        <p class="max-w-md text-muted-foreground">{{ message.body }}</p>
        <Button v-if="needsLogin" as-child>
            <a :href="route('login')">Log in</a>
        </Button>
        <Button v-else as-child>
            <Link :href="route('dashboard')">Back to my dashboard</Link>
        </Button>
    </main>
</template>
