<script setup lang="ts">
import FormField from '@/components/hms/FormField.vue';
import { selectClass } from '@/components/hms/styles';
import { NO_SPECIALTY } from '@/composables/useSpecialtyFilter';

defineProps<{
    id: string;
    specialties: { id: string; name: string }[];
    hasUnassigned: boolean;
}>();

const model = defineModel<string>({ required: true });
</script>

<template>
    <FormField :id="id" label="Specialty">
        <template #default="{ id: fieldId }">
            <select :id="fieldId" v-model="model" :class="[selectClass, 'h-11 text-base']" data-testid="specialty-filter">
                <option value="">All specialties</option>
                <option v-for="s in specialties" :key="s.id" :value="s.id">{{ s.name }}</option>
                <option v-if="hasUnassigned" :value="NO_SPECIALTY">No specialty assigned</option>
            </select>
        </template>
    </FormField>
</template>
