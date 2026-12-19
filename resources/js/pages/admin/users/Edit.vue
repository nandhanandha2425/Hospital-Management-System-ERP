<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import type { BranchOption, BundleOption, DepartmentOption, ManagedUser, RoleOption, UserFormData } from './types';
import UserForm from './UserForm.vue';

const props = defineProps<{
    user: ManagedUser;
    roles: RoleOption[];
    bundles: BundleOption[];
    branches: BranchOption[];
    departments: DepartmentOption[];
}>();

const resetForm = useForm({ reason: '' });
const resetTwoFactor = () =>
    resetForm.post(route('admin.users.two-factor.reset', { user: props.user.id }), {
        preserveScroll: true,
        onSuccess: () => resetForm.reset(),
    });

const manageable = new Set(props.branches.map((b) => b.id));

const initial: UserFormData = {
    name: props.user.name,
    email: props.user.email,
    staff_id: props.user.staff_id ?? '',
    department_id: props.user.department_id,
    roles: [...props.user.roles],
    branches: props.user.branches.map((b) => b.id).filter((id) => manageable.has(id)),
};
</script>

<template>
    <Head title="Edit staff account" />

    <AppLayout
        :breadcrumbs="[
            { title: 'Staff accounts', href: '/admin/users' },
            { title: 'Edit', href: `/admin/users/${user.id}/edit` },
        ]"
    >
        <div class="p-4">
            <Heading :title="`Edit ${user.name}`" description="Role and branch changes are audited." />
            <UserForm
                :initial="initial"
                method="put"
                :action="route('admin.users.update', { user: user.id })"
                :roles="roles"
                :bundles="bundles"
                :branches="branches"
                :departments="departments"
                submit-label="Save changes"
            />

            <section v-if="user.two_factor_required" class="mt-8 max-w-xl space-y-3 rounded-lg border p-4" aria-labelledby="tf-heading">
                <h2 id="tf-heading" class="text-base font-semibold">Two-factor authentication</h2>
                <p class="text-sm text-muted-foreground">
                    {{ user.two_factor_enrolled ? 'Enrolled.' : 'Not enrolled yet. They will be asked at next login.' }}
                    Reset only after a lost or replaced device: it signs them out and they must enrol again. The reason is saved in the audit log.
                </p>
                <form v-if="user.two_factor_enrolled" class="flex flex-col gap-2 sm:flex-row sm:items-end" @submit.prevent="resetTwoFactor">
                    <div class="grid flex-1 gap-1">
                        <Label for="tf-reason">Reason</Label>
                        <Input id="tf-reason" v-model="resetForm.reason" placeholder="Phone lost, verified in person" />
                        <InputError :message="resetForm.errors.reason" />
                    </div>
                    <Button type="submit" variant="destructive" :disabled="resetForm.processing">Reset two-factor</Button>
                </form>
            </section>
        </div>
    </AppLayout>
</template>
