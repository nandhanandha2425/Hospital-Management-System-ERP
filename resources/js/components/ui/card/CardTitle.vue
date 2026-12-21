<script setup lang="ts">
import { cn } from '@/lib/utils';
import type { HTMLAttributes } from 'vue';

const props = defineProps<{
    class?: HTMLAttributes['class'];
}>();
</script>

<template>
    <h3 :class="cn('font-display text-2xl font-semibold leading-tight tracking-normal', props.class)">
        <slot />
    </h3>
</template>
