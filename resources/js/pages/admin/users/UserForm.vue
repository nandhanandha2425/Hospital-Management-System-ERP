<script setup lang="ts">
import { selectClass } from '@/components/hms/styles';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { BranchOption, BundleOption, DepartmentOption, RoleOption, UserFormData } from './types';

const props = defineProps<{
    initial: UserFormData;
    method: 'post' | 'put';
    action: string;
    roles: RoleOption[];
    bundles: BundleOption[];
    branches: BranchOption[];
    departments: DepartmentOption[];
    submitLabel: string;
}>();

const form = useForm<UserFormData>({ ...props.initial });

/** The specialty only applies to doctors; it is saved empty for everyone else. */
const isDoctor = computed(() => form.roles.includes('doctor'));

const submit = () => form.submit(props.method, props.action);

const labelFor = (name: string) => props.roles.find((r) => r.name === name)?.label ?? name;
</script>

<template>
    <form class="max-w-xl space-y-6" @submit.prevent="submit">
        <div class="grid gap-2">
            <Label for="name">Full name</Label>
            <Input id="name" v-model="form.name" required autocomplete="off" />
            <InputError :message="form.errors.name" />
        </div>

        <div class="grid gap-2">
            <Label for="email">Work email (used to log in)</Label>
            <Input id="email" v-model="form.email" type="email" required autocomplete="off" />
            <InputError :message="form.errors.email" />
        </div>

        <div class="grid gap-2">
            <Label for="staff_id">Staff ID (optional)</Label>
            <Input id="staff_id" v-model="form.staff_id" autocomplete="off" />
            <InputError :message="form.errors.staff_id" />
        </div>

        <fieldset class="grid gap-2">
            <legend class="mb-2 text-sm font-medium">Roles</legend>
            <label v-for="role in roles" :key="role.name" class="flex items-center gap-2 text-sm">
                <input v-model="form.roles" type="checkbox" :value="role.name" class="size-4" />
                {{ role.label }}
            </label>
            <InputError :message="form.errors.roles" />
        </fieldset>

        <div v-if="isDoctor" class="grid gap-2">
            <Label for="department_id">Department / Specialty</Label>
            <select id="department_id" v-model="form.department_id" :class="selectClass" aria-describedby="department-help">
                <option :value="null">Not assigned yet</option>
                <option v-for="department in departments" :key="department.id" :value="department.id">{{ department.name }}</option>
            </select>
            <p id="department-help" class="text-sm text-muted-foreground">
                Reception sees this next to the doctor's name and can filter doctors by it. Past appointments and visits are not changed.
            </p>
            <InputError :message="form.errors.department_id" />
        </div>

        <fieldset v-if="bundles.length" class="grid gap-2">
            <legend class="mb-2 text-sm font-medium">Extra permissions</legend>
            <label v-for="bundle in bundles" :key="bundle.name" class="flex items-center gap-2 text-sm">
                <input v-model="form.roles" type="checkbox" :value="bundle.name" class="size-4" />
                {{ bundle.label }}
                <span class="text-muted-foreground">(needs {{ labelFor(bundle.requires) }})</span>
            </label>
        </fieldset>

        <fieldset class="grid gap-2">
            <legend class="mb-2 text-sm font-medium">Branches</legend>
            <label v-for="branch in branches" :key="branch.id" class="flex items-center gap-2 text-sm">
                <input v-model="form.branches" type="checkbox" :value="branch.id" class="size-4" />
                {{ branch.code }} · {{ branch.name }}
            </label>
            <InputError :message="form.errors.branches" />
        </fieldset>

        <Button type="submit" :disabled="form.processing">{{ submitLabel }}</Button>
    </form>
</template>
