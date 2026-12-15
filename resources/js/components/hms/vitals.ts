import type { VitalsRecord } from '@/types/hms';

export type VitalKey = 'systolic' | 'diastolic' | 'pulse' | 'temperature_c' | 'weight_kg' | 'height_cm' | 'spo2';

export interface VitalRange {
    label: string;
    unit: string;
    /** Values outside are rejected as implausible (likely a typing error). */
    hardMin: number;
    hardMax: number;
    /** Values outside are accepted but flagged for a re-check. Adult reference ranges. */
    normalMin?: number;
    normalMax?: number;
    step: number;
}

export const VITAL_RANGES: Record<VitalKey, VitalRange> = {
    systolic: { label: 'BP systolic', unit: 'mmHg', hardMin: 50, hardMax: 260, normalMin: 90, normalMax: 140, step: 1 },
    diastolic: { label: 'BP diastolic', unit: 'mmHg', hardMin: 30, hardMax: 160, normalMin: 60, normalMax: 90, step: 1 },
    pulse: { label: 'Pulse', unit: 'bpm', hardMin: 20, hardMax: 250, normalMin: 60, normalMax: 100, step: 1 },
    temperature_c: { label: 'Temperature', unit: '°C', hardMin: 30, hardMax: 45, normalMin: 36.1, normalMax: 37.5, step: 0.1 },
    weight_kg: { label: 'Weight', unit: 'kg', hardMin: 0.3, hardMax: 400, step: 0.1 },
    height_cm: { label: 'Height', unit: 'cm', hardMin: 30, hardMax: 250, step: 0.5 },
    spo2: { label: 'SpO2', unit: '%', hardMin: 50, hardMax: 100, normalMin: 95, step: 1 },
};

export const VITAL_KEYS = Object.keys(VITAL_RANGES) as VitalKey[];

export type VitalFlag = 'low' | 'high' | null;

export function flagFor(key: VitalKey, value: number | null): VitalFlag {
    if (value === null || value === undefined) return null;
    const r = VITAL_RANGES[key];
    if (r.normalMin !== undefined && value < r.normalMin) return 'low';
    if (r.normalMax !== undefined && value > r.normalMax) return 'high';
    return null;
}

export interface VitalsValidation {
    errors: Partial<Record<VitalKey, string>>;
    warnings: Partial<Record<VitalKey, string>>;
    hasAnyValue: boolean;
}

/** null when blank, NaN when not a number. */
export function parseVital(raw: string): number | null {
    const t = raw.trim();
    if (t === '') return null;
    const n = Number(t);
    return Number.isFinite(n) ? n : Number.NaN;
}

export function validateVitals(values: Record<VitalKey, string>): VitalsValidation {
    const errors: VitalsValidation['errors'] = {};
    const warnings: VitalsValidation['warnings'] = {};
    let hasAnyValue = false;

    for (const key of VITAL_KEYS) {
        const r = VITAL_RANGES[key];
        const n = parseVital(values[key]);
        if (n === null) continue;
        hasAnyValue = true;
        if (Number.isNaN(n)) {
            errors[key] = `${r.label} must be a number.`;
        } else if (n < r.hardMin || n > r.hardMax) {
            errors[key] = `${r.label} must be between ${r.hardMin} and ${r.hardMax} ${r.unit}.`;
        } else {
            const f = flagFor(key, n);
            if (f === 'low') warnings[key] = `Low: below ${r.normalMin} ${r.unit}. Please re-check the reading.`;
            if (f === 'high') warnings[key] = `High: above ${r.normalMax} ${r.unit}. Please re-check the reading.`;
        }
    }

    const sys = parseVital(values.systolic);
    const dia = parseVital(values.diastolic);
    if ((sys === null) !== (dia === null)) {
        const missing: VitalKey = sys === null ? 'systolic' : 'diastolic';
        errors[missing] ??= 'Enter both systolic and diastolic, or leave both blank.';
    } else if (sys !== null && dia !== null && !Number.isNaN(sys) && !Number.isNaN(dia) && dia >= sys) {
        errors.diastolic ??= 'Diastolic must be lower than systolic.';
    }

    return { errors, warnings, hasAnyValue };
}

export function bmi(weightKg: number | null, heightCm: number | null): number | null {
    if (!weightKg || !heightCm) return null;
    const m = heightCm / 100;
    return Math.round((weightKg / (m * m)) * 10) / 10;
}

/** Parts of a one-line summary, e.g. ["BP 128/82", "Pulse 78", "SpO2 98%", "Temp 37.1 °C"]. */
export function summarizeVitals(v: VitalsRecord): string[] {
    const parts: string[] = [];
    if (v.systolic !== null && v.diastolic !== null) parts.push(`BP ${v.systolic}/${v.diastolic}`);
    if (v.pulse !== null) parts.push(`Pulse ${v.pulse}`);
    if (v.spo2 !== null) parts.push(`SpO2 ${v.spo2}%`);
    if (v.temperature_c !== null) parts.push(`Temp ${v.temperature_c} °C`);
    return parts;
}

export function hasAbnormal(v: VitalsRecord): boolean {
    return VITAL_KEYS.some((k) => flagFor(k, v[k]) !== null);
}
