<script setup lang="ts">
defineProps<{ step: 1 | 2 | 3; title: string }>();
</script>

<template>
    <div class="mb-5">
        <p class="text-sm font-semibold text-primary">Step {{ step }} of 3</p>
        <ol class="mt-2 flex gap-1.5" aria-hidden="true">
            <li v-for="n in 3" :key="n" class="h-1.5 flex-1 rounded-full" :class="n <= step ? 'bg-primary' : 'bg-muted'" />
        </ol>
        <h1 class="mt-3 text-2xl font-semibold">{{ title }}</h1>
    </div>
</template>
