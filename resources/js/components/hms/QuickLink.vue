<script setup lang="ts">
import { buttonVariants } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/vue3';

// A page shortcut drawn as a real button: big enough to hit on a tablet, easy to see on a dashboard.
// `primary` marks the one thing most people come to this page to do.
defineProps<{ href: string; primary?: boolean }>();
</script>

<template>
    <Link :href="href" :class="cn(buttonVariants({ variant: primary ? 'default' : 'outline' }), 'min-h-11 px-5 text-base')">
        <slot />
    </Link>
</template>
