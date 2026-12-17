<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';
import { ref } from 'vue';

const useRecovery = ref(false);
const form = useForm({ code: '', recovery_code: '' });

const toggle = () => {
    useRecovery.value = !useRecovery.value;
    form.reset();
    form.clearErrors();
};

const submit = () => {
    form.post(route('two-factor.verify'), { onFinish: () => form.reset() });
};
</script>

<template>
    <AuthLayout
        title="Two-factor verification"
        :description="useRecovery ? 'Enter one of your saved recovery codes.' : 'Enter the 6-digit code from your authenticator app.'"
    >
        <Head title="Two-factor verification" />

        <form @submit.prevent="submit" class="space-y-6">
            <div v-if="!useRecovery" class="grid gap-2">
                <Label for="code">Authenticator code</Label>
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

            <div v-else class="grid gap-2">
                <Label for="recovery_code">Recovery code</Label>
                <Input
                    id="recovery_code"
                    v-model="form.recovery_code"
                    autocomplete="off"
                    maxlength="16"
                    class="mt-1 block w-full text-center font-mono tracking-wider"
                    placeholder="abcde-12345"
                    required
                    autofocus
                />
                <InputError :message="form.errors.recovery_code" />
            </div>

            <Button class="w-full" :disabled="form.processing">
                <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                Verify
            </Button>
        </form>

        <div class="mt-6 flex flex-col items-center gap-2 text-sm text-muted-foreground">
            <button type="button" class="underline" @click="toggle">
                {{ useRecovery ? 'Use my authenticator app instead' : 'Use a recovery code instead' }}
            </button>
            <p v-if="!useRecovery">Lost your phone? Ask an administrator to reset your two-factor setup.</p>
            <Link :href="route('logout')" method="post" as="button" class="underline">Log out</Link>
        </div>
    </AuthLayout>
</template>
