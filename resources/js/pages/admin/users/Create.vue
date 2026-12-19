<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head } from '@inertiajs/vue3';
import type { BranchOption, BundleOption, DepartmentOption, RoleOption, UserFormData } from './types';
import UserForm from './UserForm.vue';

const props = defineProps<{
    roles: RoleOption[];
    bundles: BundleOption[];
    branches: BranchOption[];
    departments: DepartmentOption[];
}>();

const initial: UserFormData = {
    name: '',
    email: '',
    staff_id: '',
    department_id: null,
    roles: [],
    branches: props.branches.length === 1 ? [props.branches[0].id] : [],
};
</script>

<template>
    <Head title="Add staff account" />

    <AppLayout
        :breadcrumbs="[
            { title: 'Staff accounts', href: '/admin/users' },
            { title: 'Add', href: '/admin/users/create' },
        ]"
    >
        <div class="p-4">
            <Heading title="Add staff account" description="A password is generated and shown once after saving." />
            <UserForm
                :initial="initial"
                method="post"
                :action="route('admin.users.store')"
                :roles="roles"
                :bundles="bundles"
                :branches="branches"
                :departments="departments"
                submit-label="Create account"
            />
        </div>
    </AppLayout>
</template>
