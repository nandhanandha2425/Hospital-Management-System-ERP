const TZ = 'Asia/Kolkata';

export function formatTime(iso: string | null | undefined): string {
    if (!iso) return '';
    return new Intl.DateTimeFormat('en-IN', { hour: '2-digit', minute: '2-digit', hour12: true, timeZone: TZ }).format(new Date(iso));
}

export function formatTimeSeconds(date: Date): string {
    return new Intl.DateTimeFormat('en-IN', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true, timeZone: TZ }).format(date);
}

export function formatDate(iso: string | null | undefined): string {
    if (!iso) return '';
    return new Intl.DateTimeFormat('en-IN', { day: '2-digit', month: 'short', year: 'numeric', timeZone: TZ }).format(new Date(iso));
}

export function formatDateLong(iso: string): string {
    return new Intl.DateTimeFormat('en-IN', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: TZ }).format(new Date(iso));
}

export function formatWait(minutes: number | null | undefined): string {
    if (minutes === null || minutes === undefined) return 'n/a';
    if (minutes < 60) return `${minutes} min`;
    return `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
}

export const sexLabel: Record<'female' | 'male' | 'other', string> = { female: 'Female', male: 'Male', other: 'Other' };
export const sexShort: Record<'female' | 'male' | 'other', string> = { female: 'F', male: 'M', other: 'O' };

/** Whole years from a YYYY-MM-DD date of birth relative to `today` (defaults to now). */
export function ageFromDob(dob: string, today: Date = new Date()): number | null {
    const d = new Date(dob);
    if (Number.isNaN(d.getTime())) return null;
    let age = today.getUTCFullYear() - d.getUTCFullYear();
    const m = today.getUTCMonth() - d.getUTCMonth();
    if (m < 0 || (m === 0 && today.getUTCDate() < d.getUTCDate())) age--;
    return age;
}

export function normalizeName(name: string): string {
    return name.trim().replace(/\s+/g, ' ').toLowerCase();
}
