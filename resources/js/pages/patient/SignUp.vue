<script setup lang="ts">
import { selectClass } from '@/components/hms/styles';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PatientLayout from '@/layouts/PatientLayout.vue';
import { cn } from '@/lib/utils';
import type { PortalOption } from '@/types/patient';
import { useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';

const props = defineProps<{ mobile_masked: string; branches: PortalOption[]; max_dob: string; min_age: number }>();

const form = useForm({
    name: '',
    dob: '',
    gender: '',
    branch_id: props.branches.length === 1 ? props.branches[0].id : '',
    own_details: false,
});

const genders = [
    { value: 'female', label: 'Female' },
    { value: 'male', label: 'Male' },
    { value: 'other', label: 'Other' },
];

function submit() {
    form.post('/patient/sign-up', { preserveScroll: true });
}
</script>

<template>
    <PatientLayout title="Create your account" :nav="false">
        <div class="mx-auto max-w-md">
            <h1 class="text-2xl font-semibold">Tell us about yourself</h1>
            <p class="mt-2 text-base text-muted-foreground">
                Your mobile number <span class="font-semibold text-foreground">{{ mobile_masked }}</span> is verified. Enter your details as they
                appear on your ID.
            </p>

            <form class="mt-6 grid gap-6" novalidate @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="name" class="text-base">Full name</Label>
                    <Input
                        id="name"
                        v-model="form.name"
                        autocomplete="name"
                        class="h-12 text-lg md:text-lg"
                        :aria-invalid="Boolean(form.errors.name)"
                        autofocus
                    />
                    <InputError :message="form.errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="dob" class="text-base">Date of birth</Label>
                    <Input
                        id="dob"
                        v-model="form.dob"
                        type="date"
                        :max="max_dob"
                        autocomplete="bday"
                        class="h-12 text-lg md:text-lg"
                        :aria-invalid="Boolean(form.errors.dob)"
                        aria-describedby="dob-help"
                    />
                    <p id="dob-help" class="text-sm text-muted-foreground">
                        Online sign-up is for adults ({{ min_age }} or older). Please register a child at Reception.
                    </p>
                    <InputError :message="form.errors.dob" />
                </div>

                <fieldset class="grid gap-2">
                    <legend class="mb-2 text-base font-medium">Gender</legend>
                    <div class="grid grid-cols-3 gap-2">
                        <label
                            v-for="option in genders"
                            :key="option.value"
                            :class="
                                cn(
                                    'flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-md border px-3 text-base',
                                    form.gender === option.value ? 'border-primary bg-secondary font-semibold' : 'border-input',
                                )
                            "
                        >
                            <input v-model="form.gender" type="radio" name="gender" :value="option.value" class="size-5 accent-primary" />
                            {{ option.label }}
                        </label>
                    </div>
                    <InputError :message="form.errors.gender" />
                </fieldset>

                <div v-if="branches.length > 1" class="grid gap-2">
                    <Label for="branch" class="text-base">Hospital branch you visit</Label>
                    <select id="branch" v-model="form.branch_id" :class="cn(selectClass, 'h-12 text-lg md:text-lg')">
                        <option value="" disabled>Choose a branch</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                    <InputError :message="form.errors.branch_id" />
                </div>
                <p v-else-if="branches.length === 1" class="text-base text-muted-foreground">
                    Branch: <span class="font-semibold text-foreground">{{ branches[0].name }}</span>
                </p>

                <div class="grid gap-2">
                    <label class="flex cursor-pointer items-start gap-3 rounded-md border border-input p-3 text-base">
                        <input v-model="form.own_details" type="checkbox" class="mt-0.5 size-6 shrink-0 accent-primary" />
                        <span>These are my own details. I am not signing up for someone else.</span>
                    </label>
                    <InputError :message="form.errors.own_details" />
                </div>

                <Button type="submit" class="h-12 w-full text-lg" :disabled="form.processing">
                    <LoaderCircle v-if="form.processing" class="animate-spin" />
                    Create my account
                </Button>
                <p class="text-sm text-muted-foreground">
                    If you have visited us before, Reception may check your details before your past records appear here.
                </p>
            </form>
        </div>
    </PatientLayout>
</template>
