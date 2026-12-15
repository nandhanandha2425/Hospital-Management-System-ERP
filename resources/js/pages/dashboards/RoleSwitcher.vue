<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import { Card, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps<{
    roles: { name: string; label: string; href: string }[];
}>();
</script>

<template>
    <Head title="Choose a role" />

    <AppLayout :breadcrumbs="[{ title: 'Choose a role', href: '/home/roles' }]">
        <div class="p-4">
            <Heading title="Choose a role" description="You hold several roles. Pick the workspace to open. Your permissions are the same in each." />
            <ul class="grid gap-4 md:grid-cols-3">
                <li v-for="role in roles" :key="role.name">
                    <Link :href="role.href" class="block rounded-xl focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                        <Card class="hover:bg-accent">
                            <CardHeader>
                                <CardTitle>{{ role.label }}</CardTitle>
                                <CardDescription>Open the {{ role.label.toLowerCase() }} workspace</CardDescription>
                            </CardHeader>
                        </Card>
                    </Link>
                </li>
            </ul>
        </div>
    </AppLayout>
</template>
