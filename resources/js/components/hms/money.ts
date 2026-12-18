/**
 * Shared money helpers (docs/phase3-contract.md, Money). Amounts are integer paise everywhere; these
 * functions only format for display and parse what staff type. No floating-point arithmetic on money.
 * Mirrors App\Services\Billing\Money on the server.
 */

/** Largest accepted amount: Rs 9,99,99,999.99. */
export const MAX_PAISE = 9_999_999_999;

/** Strict rupee input: digits, optional dot and one or two decimals. No signs, commas, spaces or currency text. */
const RUPEES = /^(\d{1,8})(?:\.(\d{1,2}))?$/;

/** Indian digit grouping of a string of digits: 1234567 -> 12,34,567. */
function groupIndian(digits: string): string {
    if (digits.length <= 3) return digits;
    const last3 = digits.slice(-3);
    const rest = digits.slice(0, -3);
    return `${rest.replace(/\B(?=(\d{2})+(?!\d))/g, ',')},${last3}`;
}

/** 123450 -> "Rs 1,234.50"; 123456700 -> "Rs 12,34,567.00"; -5000 -> "-Rs 50.00". */
export function formatRupees(paise: number): string {
    if (!Number.isSafeInteger(paise)) return 'Rs —';
    const abs = Math.abs(paise);
    const whole = Math.floor(abs / 100).toString();
    const fraction = (abs % 100).toString().padStart(2, '0');
    return `${paise < 0 ? '-' : ''}Rs ${groupIndian(whole)}.${fraction}`;
}

/**
 * Strict parse of a rupee amount typed by staff into integer paise, by string handling only:
 * "1234.5" -> 123450, "0.05" -> 5. Returns null for anything else ("1,000", "-1", "1.005", "Rs 10", "").
 * Zero is a valid amount here; callers decide whether zero is allowed.
 */
export function rupeesToPaise(input: string): number | null {
    const match = RUPEES.exec(input);
    if (!match) return null;
    return Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));
}

/** Paise -> the plain rupee string for an input field: 123450 -> "1234.50". */
export function paiseToRupeeInput(paise: number): string {
    return `${Math.floor(paise / 100)}.${(paise % 100).toString().padStart(2, '0')}`;
}

export const paymentMethodLabel: Record<string, string> = { cash: 'Cash', card: 'Card', upi: 'UPI', other: 'Other' };

export const invoiceStatusLabel: Record<string, string> = { draft: 'Draft', issued: 'Issued', cancelled: 'Cancelled' };

export const invoiceStatusTone: Record<string, 'neutral' | 'info' | 'success' | 'warning' | 'danger'> = {
    draft: 'neutral',
    issued: 'info',
    cancelled: 'danger',
};
