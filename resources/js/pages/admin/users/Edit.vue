<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head } from '@inertiajs/vue3';
import type { BranchOption, BundleOption, ManagedUser, RoleOption, UserFormData } from './types';
import UserForm from './UserForm.vue';

const props = defineProps<{
    user: ManagedUser;
    roles: RoleOption[];
    bundles: BundleOption[];
    branches: BranchOption[];
}>();

const manageable = new Set(props.branches.map((b) => b.id));

const initial: UserFormData = {
    name: props.user.name,
    email: props.user.email,
    staff_id: props.user.staff_id ?? '',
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
                submit-label="Save changes"
            />
        </div>
    </AppLayout>
</template>
