<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import Notice from '@/components/patient/Notice.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PatientLayout from '@/layouts/PatientLayout.vue';
import type { PortalPageProps } from '@/types/patient';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { LifeBuoy, LoaderCircle, Phone } from 'lucide-vue-next';
import { computed } from 'vue';

defineProps<{ sms_available: boolean }>();

const page = usePage<PortalPageProps>();
const portal = computed(() => page.props.portal);
const form = useForm({ mobile: '' });

function submit() {
    form.post('/patient/sign-in', { preserveScroll: true });
}
</script>

<template>
    <PatientLayout title="Sign in" :nav="false">
        <div class="mx-auto max-w-md">
            <h1 class="text-2xl font-semibold">Sign in or create your account</h1>
            <p class="mt-2 text-base text-muted-foreground">
                Book appointments, and see your reports and bills. Enter your mobile number and we will send you a 6-digit code by SMS.
            </p>

            <Notice v-if="!sms_available" tone="warning" class="mt-5">
                Online sign-in is not available right now. Please call
                <a :href="`tel:${portal?.help_phone}`" class="font-semibold underline">{{ portal?.help_phone }}</a> to book.
            </Notice>

            <form v-else class="mt-6 grid gap-5" novalidate @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="mobile" class="text-base">Mobile number</Label>
                    <div class="flex items-stretch">
                        <span
                            class="inline-flex items-center rounded-l-md border border-r-0 border-input bg-muted px-3 text-base text-muted-foreground"
                        >
                            +91
                        </span>
                        <Input
                            id="mobile"
                            v-model="form.mobile"
                            type="tel"
                            inputmode="numeric"
                            autocomplete="tel-national"
                            maxlength="14"
                            placeholder="10-digit mobile number"
                            class="h-12 rounded-l-none text-lg md:text-lg"
                            :aria-invalid="Boolean(form.errors.mobile)"
                            aria-describedby="mobile-help"
                            autofocus
                        />
                    </div>
                    <p id="mobile-help" class="text-sm text-muted-foreground">
                        New here? Enter your own mobile number. Each number has one online account.
                    </p>
                    <InputError :message="form.errors.mobile" />
                </div>

                <Button type="submit" class="h-12 w-full text-lg" :disabled="form.processing">
                    <LoaderCircle v-if="form.processing" class="animate-spin" />
                    Send code
                </Button>
            </form>

            <section class="mt-8 rounded-xl border border-border bg-secondary/60 p-4" aria-labelledby="help-heading">
                <h2 id="help-heading" class="flex items-center gap-2 text-lg font-semibold">
                    <LifeBuoy class="size-5 text-primary" aria-hidden="true" />
                    Need help?
                </h2>
                <p class="mt-1 text-base">Call us and we will help you sign in or book.</p>
                <a
                    :href="`tel:${portal?.help_phone}`"
                    class="mt-3 inline-flex min-h-12 items-center gap-2 rounded-md bg-background px-4 text-lg font-semibold text-primary ring-1 ring-border"
                >
                    <Phone class="size-5" aria-hidden="true" />
                    {{ portal?.help_phone }}
                </a>
                <p class="mt-2 text-sm text-muted-foreground">{{ portal?.help_hours }}</p>
                <Link href="/patient/help" class="mt-3 inline-flex min-h-11 items-center text-base font-semibold text-primary underline">
                    Questions and answers
                </Link>
            </section>

            <p class="mt-8 text-center text-sm text-muted-foreground">Hospital staff? <a href="/login" class="underline">Staff login</a></p>
        </div>
    </PatientLayout>
</template>
