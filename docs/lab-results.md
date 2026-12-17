# Lab results: entry, two-person approval, amendment, clinician access

Workstream files: `app/Services/Lab/Result*.php`, `app/Services/Lab/LabResultConflict.php`,
`app/Http/Controllers/Lab/Result*Controller.php`, `app/Http/Requests/Lab/Result*Request.php`,
`app/Policies/LabResultPolicy.php`, `routes/lab-results.php`, `resources/js/pages/hms/lab/{ResultEntry,ApprovalQueue,ResultShow}.vue`,
`resources/js/components/hms/LabResultsPanel.vue`, `resources/js/components/hms/labResults/*`, `tests/Feature/LabResults/*`.
The shared rules are in `docs/phase2-contract.md`.

## Flow

```
item received --enter (lab.results.enter)--> result v1 `entered`, item `entered`
  --approve (lab.results.approve, NOT the entrant)--> result `approved`, item `approved` (doctor can see it)
  --return  (lab.results.approve, NOT the entrant, reason)--> result `returned`, item back to `received`
                                                              (re-entry inserts the NEXT version; the returned one stays as history)
approved --amend (lab.results.enter, reason)--> v(N+1) `entered`, item `entered`; doctors still see vN
  --approve--> v(N+1) `approved`, vN `superseded`, item `approved`, doctor_viewed_at reset (shows as new again)
  --return --> v(N+1) `returned`, item stays `approved` (vN is still the valid result)
```

## The approval rule (segregation of duties)

`ResultService::approve()` and `::return()` lock the item row, then the result row (`lockForUpdate`, one
transaction), and call `Approvals::canApproveLabResult($user, $locked->entered_by)` on the **stored** entrant.
Nothing in the request body is read: `approved_by`, `entered_by` or `status` sent by a client are ignored.
The entrant can never approve or return their own entry, even a senior technician holding `lab.results.approve`;
for a correction the entrant is the person who typed the correction. The policy (`LabResultPolicy::approve`) runs
the same check first so the HTTP answer is a 403; the service check is the authoritative one. A second approval
of the same result (double click, two approvers racing) finds the row no longer `entered` and gets a 409.

The model adds a last line of defence (`LabResult::booted`): an `entered` row can only move to `approved` with an
approver different from the entrant, or to `returned` with a returner and reason; value, unit, range, flag and entrant
never change. `approved` rows are immutable except the flip to `superseded`, which is allowed only when a newer version
of the same item is already approved. `returned` and `superseded` rows are frozen. No row is ever deleted.
Raw query-builder writes bypass model events: do not use them on `lab_results`.

## Flag

Computed on the server at entry from the catalogue (`ResultFlagger`), never from the request. Numeric values must be
plain decimals (up to 4 decimals). Bounds are inclusive and checked critical-first: `<= critical_low` is
`critical_low`, `>= critical_high` is `critical_high` (a value exactly at a critical limit is critical, fail safe);
`< ref_low` is `low`, `> ref_high` is `high`; the reference limits themselves are `normal`. Non-numeric tests are
`abnormal` when the value differs from `ref_text` (trimmed, case-insensitive), `normal` when it matches or no
`ref_text` is set. Unit and reference range are snapshotted on the result row.

## Who sees what

| Viewer | `lab.results.for-encounter` (JSON) / `lab.results.show` (page) |
|---|---|
| Doctor (any role set that includes `doctor`) with `lab.results.view`, same branch | Only the current **approved** version per item; `correction_pending` flag, never the pending value. The page 404s when the item has no approved result. |
| Lab staff (`lab.results.enter` or `.approve`, not a doctor) | Every version with entrant, approver, returner, reasons. |
| Nurse, reception, billing, pharmacist, admin | 403 (no `lab.results.view`). |
| Another branch | 404. |

Opening `lab.results.show` is audited as `lab.result.viewed` for every viewer. When the ordering doctor opens an
approved result, `lab_order_items.doctor_viewed_at` is set; the doctor dashboard's "Results ready" counts approved
items on that doctor's orders with `doctor_viewed_at` null (`DashboardStats::doctorResultsReady`).

## Audit trail

| Action | Entity | Reason | Metadata |
|---|---|---|---|
| `lab.result.entered` | result | - | `lab_order_item_id`, `lab_order_id`, `version`, `entered_by` |
| `lab.result.approved` | result | - | `lab_order_item_id`, `version`, `entered_by`, `approved_by`, `superseded_result_ids` |
| `lab.result.returned` | result | return reason | `lab_order_item_id`, `version`, `entered_by`, `returned_by`, `item_status` |
| `lab.result.amended` | new version | amend reason | `lab_order_item_id`, `version`, `previous_result_id`, `entered_by` |
| `lab.result.viewed` | shown version | - | `lab_order_item_id`, `version`, `ordering_doctor` |

Result values, flags, comments and patient details are never written to audit metadata or the application log
(`tests/Feature/LabResults/ResultAuditTest.php` checks both and runs `audit:verify`).

## Routes (`routes/lab-results.php`, prefix `lab-results`)

| Name | Method + path | Permission |
|---|---|---|
| `lab.results.entry` | GET `entry` | `lab.results.enter` |
| `lab.results.store` | POST `items/{item}/result` | `lab.results.enter` |
| `lab.results.amend` | POST `items/{item}/amend` | `lab.results.enter` |
| `lab.results.approval-queue` | GET `approvals` | `lab.results.approve` |
| `lab.results.approve` | POST `{result}/approve` | `lab.results.approve` + not the entrant |
| `lab.results.return` | POST `{result}/return` | `lab.results.approve` + not the entrant |
| `lab.results.for-encounter` | GET `encounters/{encounter}` (JSON) | `lab.results.view` |
| `lab.results.show` | GET `items/{item}` | `lab.results.view` |

## Panel

`<LabResultsPanel :encounter-id="encounter.id" />` loads `lab.results.for-encounter`, lists critical results first in a
highlighted alert block, and shows value, unit, reference range, a flag pill (colour + icon + text), the approved-by
line and an "Amended" badge. It handles 403/404 with a "no access" message, so it can be mounted for any viewer.
