/**
 * Money helpers for the refunds screens. Amounts are integer paise everywhere; these functions only
 * format for display and parse what staff type. No floating-point arithmetic on money.
 *
 * Same output as billing-core's `money.ts` (`formatRupees(paise)` -> `Rs 1,234.50`, Indian digit grouping
 * `12,34,567.00`). Kept separate only because both were built in parallel; the integrator may swap
 * imports to `money.ts`.
 */

/** Indian digit grouping of a non-negative integer string: 1234567 -> 12,34,567. */
function groupIndian(digits: string): string {
    if (digits.length <= 3) return digits;
    const last3 = digits.slice(-3);
    const rest = digits.slice(0, -3);
    return `${rest.replace(/\B(?=(\d{2})+(?!\d))/g, ',')},${last3}`;
}

/** 123450 -> "Rs 1,234.50"; -5000 -> "-Rs 50.00". */
export function formatRupees(paise: number): string {
    if (!Number.isSafeInteger(paise)) return 'Rs —';
    const negative = paise < 0;
    const abs = Math.abs(paise);
    const rupees = Math.floor(abs / 100).toString();
    const rest = (abs % 100).toString().padStart(2, '0');
    return `${negative ? '-' : ''}Rs ${groupIndian(rupees)}.${rest}`;
}

/**
 * Parse what staff typed in rupees ("1,234.5", "250", "Rs 99.99") into integer paise by string handling only.
 * Returns null for anything that is not a positive amount with at most two decimals.
 */
export function parseRupeesToPaise(input: string): number | null {
    const cleaned = input
        .trim()
        .replace(/^rs\.?\s*/i, '')
        .replace(/,/g, '');
    const match = /^(\d{1,9})(?:\.(\d{0,2}))?$/.exec(cleaned);
    if (!match) return null;
    const paise = Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));
    return paise > 0 && Number.isSafeInteger(paise) ? paise : null;
}

/** Paise -> the plain rupee string used to prefill an amount input: 123450 -> "1234.50". */
export function paiseToInput(paise: number): string {
    return `${Math.floor(paise / 100)}.${(paise % 100).toString().padStart(2, '0')}`;
}

export const refundMethodLabel: Record<string, string> = { cash: 'Cash', card: 'Card', upi: 'UPI', other: 'Other' };

export const refundStatusLabel: Record<string, string> = { requested: 'Awaiting approval', approved: 'Approved', rejected: 'Rejected' };
