# Lab results: entry, two-person approval, amendment, clinician access, release to the patient

Workstream files: `app/Services/Lab/Result*.php`, `app/Services/Lab/LabResultConflict.php`,
`app/Http/Controllers/Lab/Result*Controller.php`, `app/Http/Requests/Lab/Result*Request.php`,
`app/Policies/LabResultPolicy.php`, `routes/lab-results.php`, `resources/js/pages/hms/lab/{ResultEntry,ApprovalQueue,ResultShow,MyResults}.vue`,
`resources/js/components/hms/LabResultsPanel.vue`, `resources/js/components/hms/labResults/*`, `tests/Feature/LabResults/*`.
The shared rules are in `docs/phase2-contract.md`.

## Flow

```
item received --enter (lab.results.enter)--> result v1 `entered`, item `entered`
  --approve (lab.results.approve, NOT the entrant)--> result `approved`, item `approved` (doctor can see it)
  --return  (lab.results.approve, NOT the entrant, reason)--> result `returned`, item back to `received`
                                                              (re-entry inserts the NEXT version; the returned one stays as history)
approved --release (lab.results.release, the treating doctor or the assigned covering doctor)--> released_by/released_at stamped: the patient portal shows it
approved --amend (lab.results.enter, reason)--> v(N+1) `entered`, item `entered`; doctors still see vN
  --approve--> v(N+1) `approved`, vN `superseded`, item `approved`, doctor_viewed_at reset (shows as new again);
               the patient no longer sees vN, and sees v(N+1) only after the doctor releases it
  --return --> v(N+1) `returned`, item stays `approved` (vN is still the valid result)
```

## Release to the patient

Approval and release are separate actions. A second lab technician's approval shows a result to doctors.
The patient portal shows it only after the **treating doctor** or **covering doctor** presses **Release to patient**
(`ResultService::release()`), on the doctor's **Lab results** page (`lab.results.mine`), the consultation's
lab panel or the result page.

- **Who:** an active doctor in the order's branch with the release permission. The treating doctor is the
  clinician who ordered the test or led the visit. An administrator can also name a covering doctor for one
  order. The service reads the assignment from the locked order. It uses the signed in clinician as the releaser.
- **Coverage:** open **Administration → Lab release coverage**. Choose the order from the list or find it by
  order number, then assign an eligible covering doctor. The assignment expires after 24 hours. You can
  replace or revoke it sooner. The covering doctor sees the order in **Lab results** while the assignment is active.
  Administrators can manage assignments within their branches and cannot assign themselves.
  The audit trail records assignment, revocation and covering releases.
- **What:** only the current `approved` version, and not while a correction of it waits for approval (409 with
  "The lab is correcting this result..."). Entered, returned and superseded versions answer 409.
- **Critical results** follow the same rule. The confirmation asks the doctor to make sure the patient has been
  told before releasing a critical result; nothing reaches the patient automatically.
- **Record:** `lab_results.released_by` and `released_at` are stamped once on that version, and audited as
  `lab.result.released`. Releasing it again changes nothing (no second audit row). There is no "un-release".
  The model guard allows the stamp only on an approved row, only with both columns, and never changes it after;
  a superseded version keeps its stamp as history.
- **Corrections:** a correction is a new version with no release. From the moment the lab starts correcting a
  released result until the doctor releases the approved correction, the patient sees the test listed as
  "Being updated. Your doctor will share the new result." on Records and on the report, with neither value, and
  the report cannot be printed (the Print button is off and the print view holds only a notice). Doctors keep
  seeing the approved version meanwhile. Once released, the new value shows as **Corrected result** with the
  date and time of the latest earlier release; the correction reason stays internal. If the approver sends the
  correction back, the released version is current again and shows as before.
- **Patient side:** `PortalRecords::labItemStates` decides per test: released and current (shown), being updated
  (released before, now correcting or awaiting release; no values), or not ready (never released; counted
  only). Only for the account's own linked records: a report link for an order with nothing ever released, or
  for someone else's order, is a 404.
- Releasing also marks the result as seen by the ordering doctor (`doctor_viewed_at`), so it leaves
  "Results ready". The doctor dashboard shows "To release to patients".
- Results approved before this step existed (migration `2026_12_24_000200`, no backfill) stay hidden from
  patients until a doctor releases them.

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
| Patient (portal) | Their own results only, after the treating or covering doctor releases them (see above). While a released result is being corrected: the test name and "Being updated", no values, no printing. Never comments or correction reasons. Staff routes are closed to patient sessions. |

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
| `lab.result.released` | released version | - | `lab_order_item_id`, `lab_order_id`, `version`, `approved_by`, `released_by` |
| `lab.results.inbox.viewed` | - | - | `route`, `method` (the doctor opened **Lab results**) |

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
| `lab.results.mine` | GET `mine` | `lab.results.release` (the doctor's results to release) |
| `lab.results.release` | POST `{result}/release` | `lab.results.release` + the treating or covering doctor |
| `lab.results.coverage.index` | GET `coverage` | `lab.results.coverage.manage` |
| `lab.results.coverage.update` / `lab.results.coverage.destroy` | PUT / DELETE `coverage/{order}` | `lab.results.coverage.manage` + order branch |
| `lab.results.for-encounter` | GET `encounters/{encounter}` (JSON) | `lab.results.view` |
| `lab.results.show` | GET `items/{item}` | `lab.results.view` |

## Panel

`<LabResultsPanel :encounter-id="encounter.id" />` loads `lab.results.for-encounter`, lists critical results first in a
highlighted alert block, and shows value, unit, reference range, a flag pill (colour + icon + text), the approved-by
line and an "Amended" badge, and whether the result was released to the patient (by whom and when). The treating
doctor gets a **Release to patient** button with a confirmation. It handles 403/404 with a "no access" message, so it
can be mounted for any viewer.
