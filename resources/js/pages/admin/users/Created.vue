<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps<{
    user: { id: number; name: string; email: string };
    password: string;
}>();
</script>

<template>
    <Head title="Account created" />

    <AppLayout :breadcrumbs="[{ title: 'Staff accounts', href: '/admin/users' }]">
        <div class="max-w-xl p-4">
            <Heading title="Account created" :description="`${user.name} can now log in with ${user.email}.`" />
            <Card>
                <CardHeader>
                    <CardTitle>Temporary password</CardTitle>
                </CardHeader>
                <CardContent class="space-y-3">
                    <p class="rounded-md bg-muted p-3 font-mono text-lg" data-testid="generated-password">{{ password }}</p>
                    <p class="text-sm text-muted-foreground">
                        This is shown only once and is not stored anywhere you can see again. Give it to the user in person. At first login they must
                        choose their own password before they can use the system.
                    </p>
                </CardContent>
            </Card>
            <Button as-child class="mt-6">
                <Link :href="route('admin.users.index')">Back to staff accounts</Link>
            </Button>
        </div>
    </AppLayout>
</template>
