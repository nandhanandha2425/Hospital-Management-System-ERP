import type { DoctorOption } from '@/components/hms/scheduling/types';
import { computed, type Ref, ref } from 'vue';

/** Filter value meaning "doctors with no specialty assigned yet". */
export const NO_SPECIALTY = 'none';

/**
 * Lets Reception narrow a doctor list by specialty without losing direct doctor selection:
 * the filter only decides which doctors the dropdown lists. Options come from the doctors
 * the server already sent (already limited to the user's branches), so nothing extra is exposed.
 */
export function useSpecialtyFilter(doctors: Ref<DoctorOption[]>) {
    /** '' = all specialties, NO_SPECIALTY = unassigned, otherwise a department id. */
    const specialty = ref('');

    const specialties = computed(() => {
        const seen = new Map<string, string>();
        for (const doctor of doctors.value) {
            if (doctor.department_id) seen.set(String(doctor.department_id), doctor.department);
        }
        return [...seen.entries()].map(([id, name]) => ({ id, name })).sort((a, b) => a.name.localeCompare(b.name));
    });

    const hasUnassigned = computed(() => doctors.value.some((d) => !d.department_id));

    /** Only worth showing once at least one doctor has a specialty. */
    const available = computed(() => specialties.value.length > 0);

    const filtered = computed(() => {
        if (specialty.value === '') return doctors.value;
        if (specialty.value === NO_SPECIALTY) return doctors.value.filter((d) => !d.department_id);
        return doctors.value.filter((d) => String(d.department_id ?? '') === specialty.value);
    });

    return { specialty, specialties, hasUnassigned, available, filtered };
}
