# Refunds and outstanding balances

Refunds use two-person approval (DECISIONS.md: "the requester can never approve their own refund").
Money is integer paise throughout; invoice figures come from `App\Services\Billing\InvoiceTotals`.

## Flow

1. **Request** (`billing.refunds.request`, billing staff): `POST /billing/payments/{payment}/refunds` with
   `amount_paise` and `reason` (5 to 255 characters). The refund is against ONE payment of an **issued**
   invoice in the user's branch. The requester is always the signed-in user; `requested_by`, `status`,
   `decided_by` and similar fields in the body are ignored.
2. **Approve** (`billing.refunds.approve`, admin): `POST /billing/refunds/{refund}/approve` with
   `refund_method` (cash, card, upi, other) and an optional `decision_note`. Records `decided_by`/`decided_at`.
3. **Reject** (same permission): `POST /billing/refunds/{refund}/reject` with a required `decision_note`
   (at least 5 characters). The reserved amount is released.

The invoice stays `issued`. Its balance is derived again: an approved refund reduces net paid
(`balance = total - (paid - approved refunds)`), so it can reappear on the outstanding report.

## The approval rule

`RefundService` is the authority; the route `can:` middleware and `RefundPolicy` only pre-check.
Inside one transaction it locks invoice -> payment -> refund (`lockForUpdate`) and then:

- calls `Approvals::canApproveRefund($user, $refund->requested_by)` with `requested_by` read from the
  **locked, stored row** (never request data or the caller's model). The requester can never approve or
  reject their own request, even when they hold both permissions (HTTP 403);
- allows a decision only on a `requested` refund; anything else is a conflict (HTTP 409 for JSON,
  a `conflict` form error for Inertia);
- on approval, refuses (409) if approved refunds on the payment plus this one would exceed the
  payment: a defence against rows written outside the service.

Amount rule on request, computed after the payment row is locked:

```
0 < amount <= payment amount - (approved refunds + still-requested refunds on that payment)
```

A pending request reserves its amount, so two requests together can never exceed the payment.

The `Refund` model is a second line of defence: a decided refund cannot be updated, no refund can be
deleted, a requested refund may only change its decision columns, and an approval by the requester is
refused even through plain Eloquent. Raw query-builder writes bypass model events: do not use them.

## Audit trail

| Action | Entity | Reason | Metadata |
| --- | --- | --- | --- |
| `billing.refund.requested` | refund | request reason | invoice_id, payment_id, amount_paise, requested_by |
| `billing.refund.approved` | refund | optional note | invoice_id, payment_id, amount_paise, refund_method, requested_by, decided_by |
| `billing.refund.rejected` | refund | rejection note | invoice_id, payment_id, amount_paise, requested_by, decided_by |
| `billing.refund.viewed` | invoice (panel) or none (list) | | route, method |
| `billing.outstanding.viewed` | none | | route, method |

No patient names, UHIDs, phone numbers or clinical text go into audit metadata or logs.

## Screens

- `billing.refunds.index` (`hms/billing/RefundList`): billing staff see the refunds they requested;
  users with `billing.refunds.approve` see all refunds in their branches, with Approve/Reject only when
  the server sets `can_decide` (never on their own request). Filter by status.
- `billing.refunds.for-invoice` (GET JSON) feeds `resources/js/components/hms/RefundPanel.vue`
  (prop `invoiceId: string`), meant for billing-core's invoice page: payments with refundable amounts,
  a request form, and the refund history with requester and decider.
- `billing.refunds.pending` (GET JSON): count of refunds this approver may decide (admin dashboard card).
- `billing.outstanding` (`hms/billing/Outstanding`, `billing.invoices.view`): issued invoices with
  balance > 0, grouped per patient, age in days from the hospital-local issue date, buckets 0-30,
  31-60 and 61+ days, search by UHID. Patient details are UHID and name only.

## Not built

Partial reversal of an approved refund, refunds not tied to a payment, and refund receipts.
