# Billing core

Invoices, payments, receipts, the price list, the consultation fee waiver and the billing dashboard.
Spec: `docs/phase3-contract.md` (Money, Billing). Refunds and the outstanding report are in `docs/refunds.md`.

## Money

- Integer paise everywhere (`*_paise`). Staff type rupees; the server parses them strictly with
  `App\Services\Billing\Money::rupeesToPaise()` (`/^\d{1,8}(\.\d{1,2})?\z/`: no sign, comma, space, currency text or third decimal).
  The UI uses `resources/js/components/hms/money.ts` (`formatRupees(paise)` -> `Rs 12,34,567.00`, `rupeesToPaise(text)` -> paise or `null`).
- `InvoiceTotals` is the only place paid / refunded / net paid / balance are derived: `balance = total - (payments - approved refunds)`.
  Requested and rejected refunds never count. Nothing derived is stored.
- Numbers: `INV/{FY}/{NNNNNN}` and `RCT/{FY}/{NNNNNN}`, FY = start year of the Indian financial year on the hospital-local date.
  One `invoice_counters` row per branch, series and FY, row-locked inside the issuing/paying transaction, so a rolled-back
  transaction never burns a number. Numbers are unique per branch (migration `2026_12_20_000400`).

## Flow

1. **New invoice** (`billing.invoices.create-for-encounter`): find the visit by UHID or token (`T-07`, today's tokens).
   Visits with a signed consultation and the fee pending are listed first. "Create invoice" opens a draft with every line that can be billed now.
2. **Draft** (`billing.invoices.edit`): proposed lines (`InvoiceBuilder`): the consultation fee (only once the consultation is signed;
   doctor's price, else the default), each lab item that is not cancelled (price per test), each dispensed item (price as dispensed).
   A source sits on at most one non-cancelled invoice (checked under the encounter row lock). Billing staff can add `other` lines,
   remove lines and set a discount (`<= subtotal`, reason required, audited).
3. **Issue** (`billing.invoices.issue`): needs at least one line and a total above zero; refused if a billed lab test was cancelled since.
   Assigns the number, freezes the lines.
4. **Payment** (`billing.payments.store`, `billing.payments.create`): issued invoices only, `0 < amount <= balance` under the invoice row lock,
   method cash / card / UPI / other, reference required for card and UPI. Each payment gets a receipt and is immutable.
   When an invoice with the consultation line is paid in full, the visit's `fee_status` becomes `paid`.
5. **Cancel** (`billing.invoices.cancel`): a draft or an issued invoice without payments, with a reason. With payments: refund instead.
6. **Fee waiver** (`billing.fee.waive`, `billing.invoices.edit`): pending fee only, reason required, refused while the fee is on a non-cancelled invoice.

Lock order is always encounter, then invoice.

## Routes (`routes/billing.php`)

| Route | Permission |
| --- | --- |
| `billing.invoices.index`, `.show`, `.print`, `.edit` (page), `billing.receipts.show` | `billing.invoices.view` (views audited) |
| `billing.invoices.create-for-encounter`, `.store` | `billing.invoices.create` |
| `billing.invoices.update` (add proposed lines), `.discount`, `.lines.store`, `.lines.destroy`, `.issue`, `.cancel`, `billing.fee.waive` | `billing.invoices.edit` |
| `billing.payments.store` | `billing.payments.create` |
| `billing.prices.index`, `.update` | `billing.prices.manage` (admin) |
| `dashboard.billing` | `role:billing` + `billing.invoices.view` |

`InvoicePolicy` / `PaymentPolicy` add the branch (another branch's record is a 404). The services re-check state on locked rows.

## Audit

`billing.invoice.created`, `billing.invoice.line.added`, `billing.invoice.line.removed`, `billing.invoice.discount.set`,
`billing.invoice.issued`, `billing.invoice.cancelled`, `billing.payment.recorded`, `billing.fee.waived`, `billing.price.updated`,
and the views `billing.invoice.viewed`, `billing.receipt.viewed`. Metadata holds ids, counts, statuses and paise; never patient names.

## Pages

`resources/js/pages/hms/billing/`: `InvoiceList`, `NewInvoice`, `InvoiceEdit`, `InvoiceShow` (renders an empty `#refunds-panel`
for the refunds panel), `PriceList`; `dashboards/Billing.vue`. Print views are Blade: `resources/views/billing/{invoice,receipt}.blade.php`.

## Not built

GST/tax lines, credit notes, partial cancellation of an issued invoice, editing a payment, IPD/package billing.
