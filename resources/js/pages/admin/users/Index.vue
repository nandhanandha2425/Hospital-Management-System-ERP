<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { ManagedUser } from './types';

defineProps<{
    status?: string | null;
    users: {
        data: ManagedUser[];
        links: { url: string | null; label: string; active: boolean }[];
    };
}>();

const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);

const deactivate = (user: ManagedUser) => {
    if (confirm(`Deactivate ${user.name}? They will be signed out immediately.`)) {
        router.post(route('admin.users.deactivate', { user: user.id }), {}, { preserveScroll: true });
    }
};

const reactivate = (user: ManagedUser) => router.post(route('admin.users.reactivate', { user: user.id }), {}, { preserveScroll: true });
</script>

<template>
    <Head title="Staff accounts" />

    <AppLayout :breadcrumbs="[{ title: 'Staff accounts', href: '/admin/users' }]">
        <div class="p-4">
            <!-- The heading and the divider are laid out here, not via <Heading>: that component renders the
                 divider as a second root node, which inside a flex row becomes a stray flex item. -->
            <header class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                <div class="min-w-0 flex-1 basis-64 space-y-0.5">
                    <h2 class="text-xl font-semibold tracking-tight">Staff accounts</h2>
                    <p class="text-sm text-muted-foreground">Accounts are deactivated, never deleted.</p>
                </div>
                <Button as-child class="shrink-0">
                    <Link :href="route('admin.users.create')">Add staff account</Link>
                </Button>
            </header>
            <Separator class="my-6" />

            <p v-if="status" class="mb-4 text-sm font-medium text-green-700" role="status">{{ status }}</p>
            <p v-if="errors.user" class="mb-4 text-sm font-medium text-destructive" role="alert">{{ errors.user }}</p>

            <div class="relative overflow-x-auto rounded-lg border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted/50">
                        <tr>
                            <th scope="col" class="px-3 py-2">Name</th>
                            <th scope="col" class="px-3 py-2">Email</th>
                            <th scope="col" class="px-3 py-2">Staff ID</th>
                            <th scope="col" class="px-3 py-2">Roles</th>
                            <th scope="col" class="px-3 py-2">Specialty</th>
                            <th scope="col" class="px-3 py-2">Branches</th>
                            <th scope="col" class="px-3 py-2">Status</th>
                            <th scope="col" class="px-3 py-2"><span class="sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="user in users.data" :key="user.id" class="border-t">
                            <td class="px-3 py-2 font-medium">{{ user.name }}</td>
                            <td class="px-3 py-2">{{ user.email }}</td>
                            <td class="px-3 py-2">{{ user.staff_id ?? '—' }}</td>
                            <td class="px-3 py-2">{{ user.roles.join(', ') }}</td>
                            <td class="px-3 py-2">
                                <template v-if="user.roles.includes('doctor')">
                                    {{ user.department ?? 'Not assigned' }}
                                </template>
                                <template v-else>—</template>
                            </td>
                            <td class="px-3 py-2">{{ user.branches.map((b) => b.code).join(', ') }}</td>
                            <td class="px-3 py-2">{{ user.is_active ? 'Active' : 'Deactivated' }}</td>
                            <td class="space-x-2 whitespace-nowrap px-3 py-2 text-right">
                                <Button as-child variant="outline" size="sm">
                                    <Link :href="route('admin.users.edit', { user: user.id })">Edit</Link>
                                </Button>
                                <Button v-if="user.is_active" variant="destructive" size="sm" @click="deactivate(user)">Deactivate</Button>
                                <Button v-else variant="secondary" size="sm" @click="reactivate(user)">Reactivate</Button>
                            </td>
                        </tr>
                        <tr v-if="users.data.length === 0">
                            <td colspan="8" class="px-3 py-6 text-center text-muted-foreground">No staff accounts in your branches.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <nav v-if="users.links.length > 3" class="mt-4 flex flex-wrap gap-2" aria-label="Pages">
                <template v-for="link in users.links" :key="link.label">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        class="rounded border px-2 py-1 text-sm"
                        :class="{ 'bg-muted font-semibold': link.active }"
                    >
                        {{ link.label.replace('&laquo;', '«').replace('&raquo;', '»') }}
                    </Link>
                </template>
            </nav>
        </div>
    </AppLayout>
</template>
