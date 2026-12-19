import type { PortalAppointment } from '@/types/patient';

/** StatusPill tone for an appointment status (the pill always shows the words too). */
export function appointmentTone(status: PortalAppointment['status']): 'neutral' | 'info' | 'success' | 'warning' | 'danger' {
    switch (status) {
        case 'booked':
            return 'success';
        case 'checked_in':
            return 'info';
        case 'cancelled':
        case 'no_show':
            return 'warning';
        default:
            return 'neutral';
    }
}
