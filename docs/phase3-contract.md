# Phase 3 contract: pharmacy and billing

Shared contract for the Phase 3 workstreams. The foundation (migration
`2026_12_19_000100_create_pharmacy_and_billing_tables.php`, enums, models, factories,
`StockService`, the `billing.prices.manage` permission, `tests/Feature/Phase3`) is on the base branch.
Do not change it without telling the integrator. If you need a schema change, add your own migration with a later timestamp.

Read `docs/phase2-contract.md` too: its "Hard rules" apply here unchanged (server-side permissions,
synthetic data only, audit sensitive actions, branch scoping, tests for denied cases, Pint/ESLint/Prettier/build/Pest before finishing).

## Money

- All amounts are integer **paise** (`*_paise`). Never floats, never decimals in PHP. Format only in the UI with a shared helper
  (`resources/js/components/hms/money.ts`, owned by the billing-core workstream: `formatRupees(paise: number): string` -> `Rs 1,234.50`
  using Indian digit grouping `12,34,567.00`).
- Currency is INR only. No GST/tax lines (out of scope, DECISIONS.md).
- Derived, never stored: `paid = sum(payments)`, `refunded = sum(refunds where status = approved)`,
  `net_paid = paid - refunded`, `balance = total - net_paid`. Implement once in `app/Services/Billing/InvoiceTotals.php`
  (billing-core owns it; the refunds workstream calls it).
- Invoice number `INV/{FY}/{NNNNNN}` and receipt number `RCT/{FY}/{NNNNNN}` where FY is the Indian financial-year start, e.g. `INV/2026/000012`
  (April to March, hospital-local date), taken from `invoice_counters` with a row lock inside the transaction. Numbers are never reused or reassigned.

## Pharmacy

`StockService` (foundation) is the ONLY way stock changes: `receive`, `consume` (FEFO, never expired/inactive batches, never negative),
`adjust`, `writeOff`. Do not write `quantity_on_hand` anywhere else. `stock_movements` and `dispensings`/`dispensing_items` are append-only.

Dispensing rules (dispensing workstream):

- Needs `prescriptions.dispense`. Prescription must be `active`, same branch. Cancelled prescriptions cannot be dispensed.
- A prescription item can be dispensed in several partial dispensings; the total dispensed for an item can never exceed the prescribed quantity.
  Prescribed quantity is `ceil(dose_count * doses_per_day * duration_days)` derived from `dose`/`frequency` when parseable ("1-0-1", "TDS", "BD", "OD", "SOS"); if it cannot be derived the pharmacist enters the quantity (max 999) and the entry is audited.
- Free-text medicines (no `medicine_id`) can be dispensed only after the pharmacist maps the line to a catalogue medicine (audited, original text kept).
- Each dispensing item records the batch, quantity and the batch's `unit_price_paise` at that moment.
- A prescription's dispense status is derived (none | partial | complete), not stored.
- Dispensing never creates or edits an invoice. The billing workstream picks up un-billed `dispensing_items` (see below).
- Audit: `pharmacy.dispensed` (prescription id, dispensing id, item count, no medicine names or patient data), `pharmacy.item.mapped`,
  `prescription.viewed` already exists. Stock actions audited by `StockService`.
- Returns/reversals are NOT in this phase (list as not built).

## Billing

Statuses (`InvoiceStatus`): `draft` -> `issued` -> (`cancelled`). Items editable only in `draft`. Issuing freezes items, assigns the number and `issued_at/by`.
An issued invoice with payments cannot be cancelled (refund instead). A draft or an unpaid issued invoice can be cancelled with a reason.
Discount: `discount_paise <= subtotal`; any discount requires `discount_reason`; audited.

Building an invoice (`InvoiceBuilder`, billing-core): given an encounter, propose lines that are not yet billed:

- consultation fee from `service_prices` (kind `consultation`; ref_id = the doctor, falling back to the default row with ref_id null),
  source `encounter`; allowed only when the consultation is signed (decision: fee collected after consultation);
- each lab order item that is not cancelled, priced from `service_prices` (kind `lab_test`, ref_id = test id); source `lab_order_item`;
- each `dispensing_item` of the encounter, priced as dispensed; source `dispensing_item`.
  A source can be on at most one non-cancelled invoice (check in the service inside the transaction; the unique rule is not in the DB).
  Billing staff can also add `other` lines by hand with a description.
  Paying the consultation fee (invoice paid in full with a consultation line) sets `encounters.fee_status = paid`; waiving is a separate audited action `billing.fee.waived`
  (reason required, `billing.invoices.edit`) that sets `fee_status = waived`.

Payments (`billing.payments.create`): only against an `issued` invoice; `0 < amount <= balance`; method cash|card|upi|other; reference required for card/upi;
row-lock the invoice while checking the balance (two cashiers must not overpay). Gets a receipt number. Printable receipt page. Payments are immutable.

Refunds (refunds workstream):

- Request: `billing.refunds.request`; against ONE payment; `0 < amount <= payment amount - (approved + still-requested refunds on that payment)`; reason required.
- Approve or reject: `billing.refunds.approve` AND `Approvals::canApproveRefund($user, $refund->requested_by)` evaluated in the service against the stored `requested_by`
  under a row lock inside the transaction; never from request data. The requester can never approve their own request, whatever roles they hold.
  Reject needs a note. A decided refund cannot be decided again (409). Approval records `refund_method`.
- Audit: `billing.refund.requested`, `billing.refund.approved` (metadata: requested_by, decided_by, amount), `billing.refund.rejected`.
- Invoice status stays `issued`; the balance is derived again after an approved refund.

Outstanding balances: report of issued invoices with `balance > 0`, per patient, with age in days; visible to `billing.invoices.view`.
Access to invoices and receipts is audited (`billing.invoice.viewed`, `billing.receipt.viewed`) via `audit.access`.

## Permissions

| Action                          | Permission                          | Extra server rule                     |
| ------------------------------- | ----------------------------------- | ------------------------------------- |
| View stock, batches, ledger     | `pharmacy.stock.view`               |                                       |
| Receive a batch                 | `pharmacy.stock.manage`             |                                       |
| Adjust / write off              | `pharmacy.stock.adjust`             | head pharmacist only; reason required |
| Dispense                        | `prescriptions.dispense`            | rules above                           |
| View a prescription to dispense | `prescriptions.view`                |                                       |
| Price list                      | `billing.prices.manage`             | admin                                 |
| Invoices view / create / edit   | `billing.invoices.view/create/edit` | edit only in draft                    |
| Record payment                  | `billing.payments.create`           | issued invoice, within balance        |
| Request refund                  | `billing.refunds.request`           |                                       |
| Approve / reject refund         | `billing.refunds.approve`           | approver != requester                 |
| Outstanding report              | `billing.invoices.view`             |                                       |

## Routes and files (one route file per workstream, one line each in `routes/hms.php`)

| Workstream          | Route file                  | Notable route names                                                                                                                                                          |
| ------------------- | --------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Pharmacy stock      | `routes/pharmacy-stock.php` | `pharmacy.stock.index`, `pharmacy.stock.receive`, `pharmacy.stock.batch`, `pharmacy.stock.adjust`, `pharmacy.stock.write-off`, `pharmacy.stock.expiry`, `dashboard.pharmacy` |
| Dispensing          | `routes/dispensing.php`     | `pharmacy.queue`, `pharmacy.prescriptions.show`, `pharmacy.dispense`, `pharmacy.map-item`, `pharmacy.dispensings.show`                                                       |
| Billing core        | `routes/billing.php`        | `billing.invoices.*`, `billing.payments.store`, `billing.receipts.show`, `billing.prices.*`, `billing.fee.waive`, `dashboard.billing`                                        |
| Refunds and reports | `routes/refunds.php`        | `billing.refunds.*`, `billing.outstanding`                                                                                                                                   |

Set the `pharmacist` role `home` to `dashboard.pharmacy` (stock workstream) and the `billing` role `home` to `dashboard.billing` (billing-core), and fix the matching tests/docs.
Each workstream adds its own `DashboardStats` method in a clearly separated block. Pages live under `resources/js/pages/hms/{pharmacy,billing}/`.
Shared files (`routes/hms.php`, `config/permissions.php`, `DashboardStats`, `HomeController`, `DatabaseSeeder`, `Consultation.vue`) belong to the integrator: keep edits to one line or one block, and list them in your report.
Docs: `docs/pharmacy-stock.md`, `docs/dispensing.md`, `docs/billing.md`, `docs/refunds.md`. Seeders: `PriceListSeeder`, `Phase3DemoSeeder` (seed workstream).
