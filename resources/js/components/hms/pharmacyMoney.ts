/**
 * Pharmacy-local money formatting (paise integer -> "Rs 1,234.50", Indian digit grouping).
 * Integer arithmetic only. The billing workstream owns the shared helper (money.ts); this one
 * exists so the stock pages do not depend on it.
 */
export function formatPaise(paise: number): string {
    const negative = paise < 0;
    const abs = Math.abs(Math.trunc(paise));
    const whole = Math.trunc(abs / 100);
    const fraction = String(abs % 100).padStart(2, '0');
    const digits = String(whole);
    const lastThree = digits.slice(-3);
    const rest = digits.slice(0, -3);
    const grouped = rest ? rest.replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' + lastThree : lastThree;
    return `${negative ? '-' : ''}Rs ${grouped}.${fraction}`;
}
