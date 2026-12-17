# Phase 2 contract: prescriptions, lab orders, samples, results

This file is the shared contract for the Phase 2 workstreams. The foundation
(migration `2026_12_18_000100_create_prescription_and_lab_tables.php`, enums,
models, factories, permissions, `FoundationTest`) is already merged on the
base branch. Do not change it without telling the integrator; if you need a
schema change, add your own new migration file with a later timestamp.

## Hard rules (from the project brief)

1. Every permission is enforced on the server (`can:` route middleware plus
   a policy or service check for ownership/state). The UI hides, the server decides.
2. Synthetic data only. Never write patient names, mobile numbers, Aadhaar,
   clinical text or result values into logs or audit `metadata`. Audit
   metadata holds ids, counts, statuses and reason text the staff typed for a
   process step (not clinical content).
3. Audit with `audit(action, entity, reason, metadata)`: who viewed or changed
   sensitive records, who approved lab results, who entered them.
4. Every query is branch-scoped through the models (`BelongsToBranch`). A row
   from another branch is a 404.
5. Money is not involved in Phase 2. No billing hooks.
6. Match Phase 1 style: string-backed enums, `restrictOnDelete`, services in
   `app/Services/<Module>`, Form Requests in `app/Http/Requests/<Module>`,
   controllers in `app/Http/Controllers/<Module>`, one route file per module,
   Pest tests under `tests/Feature/<Module>`, and the test must cover the
   denied cases (wrong role, other branch, wrong state), not just the happy path.
7. Before finishing run: `vendor/bin/pint`, `npx eslint . --fix`,
   `npm run format` (Prettier), `npm run build`, `vendor/bin/pest`.
   CI fails on Pint, ESLint, Prettier and the PHI scan (mark synthetic Aadhaar-
   like fixtures with `// phi-scan:ignore synthetic fixture`).

## Status machine of a lab order item (`LabItemStatus`)

```
ordered --collect--> collected --receive--> received --enter--> entered --approve--> approved
   ^                    |                      |                  |
   |                    +--reject (lab)--------+                  +--return (approver)--> received
   +---------- rejected sample returns to `ordered`, rejection_count++ -----------------+
ordered --cancel--> cancelled        (only while `ordered`; needs a reason)
approved --amend--> new lab_results version (item stays `approved` once the new version is approved;
                    while a correction awaits approval the item shows `entered`)
```

The order has no status column: it is derived from its items (all cancelled =
cancelled; all approved/cancelled = completed; otherwise open).

## Result versions (`lab_results`)

- Version 1 is inserted on entry with status `entered`. Entry needs
  `lab.results.enter` and item status `received`.
- Approval needs `lab.results.approve` and `App\Services\Rbac\Approvals::canApproveLabResult($user, $result->entered_by)`.
  The approver can never be the entrant (also true for a senior technician approving their own entry).
  This is checked in the service, inside the transaction, against the stored `entered_by`, never against request input.
- Approved rows are immutable: updating or deleting one throws. A correction inserts version N+1 (`amend_reason` required),
  and the previous approved version becomes `superseded` only when the new version is approved. Until then clinicians keep seeing the previous approved version.
- Return by the approver: status `returned`, `return_reason` required, item goes back to `received`.
- Clinicians (`lab.results.view`, doctor role) see ONLY `approved` results. Technicians with `lab.results.view` see all versions of items in their branch.
- Flag: computed on the server from the test catalogue at entry (`critical_low/high`, `ref_low/high`); non-numeric tests use `abnormal` vs `ref_text`.

## Permissions

| Action | Permission | Extra server rule |
|---|---|---|
| Write / edit a prescription | `prescriptions.create` / `.edit` | encounter's own doctor; consultation still `draft` |
| Cancel a prescription | `prescriptions.cancel` | own doctor (or any doctor with the permission); reason required; allowed after signing |
| View prescriptions | `prescriptions.view` | doctor, pharmacist (read-only), same branch |
| Order lab tests | `lab.orders.create` | encounter's own doctor; consultation `draft` |
| Cancel a lab item | `lab.orders.cancel` | item `ordered` only; reason required |
| View orders / worklist | `lab.orders.view` | nurse and technician see orders, not results |
| Collect sample | `lab.samples.collect` | nurse or technician; item `ordered`; assigns the accession number |
| Receive / reject sample | `lab.samples.receive` | technician; item `collected`; reject needs a reason |
| Enter result | `lab.results.enter` | item `received` |
| Approve / return | `lab.results.approve` | approver != entrant (see above) |
| View results | `lab.results.view` | doctors: approved only; technicians: all |

## Accession numbers

`lab_accession_counters` row locked per branch per day; format `L{BRANCHCODE}-{yymmdd}-{NNNN}`, e.g. `LBR1-261218-0007`.
Assigned when the sample is collected; never reused; kept on recollection of a rejected sample? NO: a recollected sample gets a NEW accession number (the old one stays in the audit log).

## Audit action names

`prescription.created`, `prescription.updated`, `prescription.cancelled`, `prescription.viewed`,
`lab.order.created`, `lab.item.cancelled`, `lab.sample.collected`, `lab.sample.received`, `lab.sample.rejected`,
`lab.result.entered`, `lab.result.approved` (metadata: `entered_by`, `approved_by`, `version`), `lab.result.returned`,
`lab.result.amended`, `lab.result.viewed` (the ordering doctor opening an approved result; also sets `doctor_viewed_at`).

## Routes (one file per workstream, registered in `routes/hms.php`)

| Workstream | Route file | Route names |
|---|---|---|
| Prescriptions | `routes/prescriptions.php` | `prescriptions.for-encounter` (GET JSON), `prescriptions.store`, `prescriptions.update`, `prescriptions.cancel`, `prescriptions.print`, `medicines.search` |
| Lab orders & samples | `routes/lab.php` | `lab.orders.for-encounter` (GET JSON), `lab.orders.store`, `lab.items.cancel`, `lab.tests.search`, `lab.worklist`, `lab.items.collect`, `lab.items.receive`, `lab.items.reject`, `dashboard.lab` |
| Lab results | `routes/lab-results.php` | `lab.results.entry` (page), `lab.results.store`, `lab.results.approval-queue`, `lab.results.approve`, `lab.results.return`, `lab.results.amend`, `lab.results.for-encounter` (GET JSON for the doctor), `lab.results.show` |

The consultation page is NOT edited by the workstreams. Each ships a self-contained panel component that
loads its own data from its `for-encounter` JSON endpoint:

- `resources/js/components/hms/PrescriptionPanel.vue` props: `encounterId: string`, `editable: boolean`
- `resources/js/components/hms/LabOrderPanel.vue` props: `encounterId: string`, `editable: boolean`
- `resources/js/components/hms/LabResultsPanel.vue` props: `encounterId: string`

The integrator mounts them in `Consultation.vue` (`editable` = consultation is a draft and the viewer owns it).

## File ownership

Each workstream owns only its own controllers, requests, services, policies, routes file, pages, components, tests, and docs section
(`docs/prescriptions.md`, `docs/lab-orders.md`, `docs/lab-results.md`). Shared files (`routes/hms.php`, `config/permissions.php`,
`app/Providers/*`, `Consultation.vue`, `HomeController`, `DatabaseSeeder`) belong to the integrator: if you need a line there, add it and
call it out in your final report so the merge is trivial; keep such edits to a single line each.
Synthetic catalogue seeders (`LabTestSeeder`, `MedicineSeeder`) are owned by the seed workstream; use factories in your tests.
