<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';

defineProps<{
    /** Server-generated SVG of the QR code (contains no user-entered text). */
    qrSvg: string;
    /** The same secret in groups of four, for typing into the app by hand. */
    secret: string;
    status?: string | null;
}>();

const form = useForm({ code: '' });

const submit = () => {
    form.post(route('two-factor.confirm'), { onFinish: () => form.reset() });
};
</script>

<template>
    <AuthLayout title="Set up two-factor authentication" description="Your role needs a second step at sign-in. This takes about a minute.">
        <Head title="Set up two-factor authentication" />

        <div v-if="status" class="mb-4 rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-sm" role="status">{{ status }}</div>

        <ol class="mb-6 list-decimal space-y-2 pl-5 text-sm">
            <li>Install an authenticator app on your phone (for example Google Authenticator, Microsoft Authenticator or Authy).</li>
            <li>Scan this code with the app, or type the key below into it.</li>
            <li>Enter the 6-digit code the app shows, then press Confirm.</li>
        </ol>

        <div class="mx-auto mb-4 w-48 rounded-md bg-white p-2" role="img" aria-label="QR code for your authenticator app" v-html="qrSvg" />

        <p class="mb-6 text-center text-sm">
            Can't scan? Key:
            <code class="select-all rounded bg-muted px-2 py-1 font-mono text-xs tracking-wider">{{ secret }}</code>
        </p>

        <form @submit.prevent="submit" class="space-y-6">
            <div class="grid gap-2">
                <Label for="code">6-digit code</Label>
                <Input
                    id="code"
                    v-model="form.code"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    maxlength="7"
                    class="mt-1 block w-full text-center font-mono text-lg tracking-widest"
                    placeholder="123456"
                    required
                    autofocus
                />
                <InputError :message="form.errors.code" />
            </div>

            <Button class="w-full" :disabled="form.processing">
                <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                Confirm and turn on
            </Button>
        </form>

        <p class="mt-6 text-center text-sm text-muted-foreground">
            <Link :href="route('logout')" method="post" as="button" class="underline">Log out</Link>
        </p>
    </AuthLayout>
</template>
