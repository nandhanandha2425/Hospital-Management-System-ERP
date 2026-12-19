# Daily reports (Phase 5)

One screen, **Daily reports** (`/reports`), with four tables, one row per hospital day, and a total row.
Filters: **From**, **To** (up to 31 days, not in the future) and **Branch** (one of your own branches, or all of them).
Quick buttons: Today, Yesterday, Last 7 days, Last 30 days. The default is the last 7 days.

All numbers are counts and rupee totals. **No patient names, UHIDs or other identifiers appear**, in the page or in the data
sent to it, so a report can be printed or shared without exposing patient records.

## Who can see it

Two permissions (see `docs/rbac.md`):

| Who | Permission | What the page shows |
| --- | --- | --- |
| Admin | `reports.payments.view` + `reports.view` | all four tables (OPD, admissions/discharges, bed occupancy, payments and refunds) |
| Billing | `reports.payments.view` | the payments and refunds table only |
| Everyone else | none | 403 (guests go to the login page) |

The route needs `reports.payments.view`; the controller decides which tables to compute from `reports.view`, so billing never
receives the OPD, admission or occupancy numbers, not even hidden in the page data. Each view is written to the audit log as
`reports.viewed`. The sidebar link is hidden for roles without access, but that is cosmetic.

Branches: every query goes through the branch scope, so a user only ever counts rows of the branches they belong to.
The Branch filter can only name one of those branches; anything else shows "Choose one of your own branches" and the default
view. A branch the user is not in cannot be reached by editing the URL.

Reception, doctors, nurses, lab and pharmacy do not get the reports.

## What each table counts

All days are **hospital days** (India time, `HOSPITAL_TIMEZONE`). Times are stored in UTC and converted, so a payment at
23:30 IST on the 14th is on the 14th, and one at 00:30 IST on the 15th is on the 15th.

| Table | Rows | Source |
|---|---|---|
| OPD visits | Visits (checked in, not cancelled), booked appointments, walk-ins, completed, cancelled | `encounters`, by token date (the OPD day) |
| Admissions and discharges | Admitted, bed moves, discharged | `admission_events` (the append-only history), by the day each happened |
| Bed occupancy | Beds occupied at the end of the day (today: right now), beds in service, percent | `admissions` stays, against active `beds` |
| Payments and refunds | Payments by method (cash, card, UPI, other), received, approved refunds, refunded, net | `payments` by received time; `refunds` with status approved, by approval time |

Choices worth knowing:

- Cancelled check-ins are counted in their own column and not as visits.
- Requested and rejected refunds move no money, so they are not in the totals. The number still waiting for approval is
  shown above the table.
- "Beds in service" is today's count. Bed set-up history is not stored, so a bed retired since a past day is not counted
  for that day. Out-of-service beds are never counted.
- "Net" is received minus refunded for the day. A refund approved today for a payment taken last week reduces today's net.
- Unpaid balances are not here: they stay on **Outstanding balances** (billing). The reports page links there for users who
  may open it.

## Reused, not rebuilt

- Day boundaries: `OpdClock` (same clock as the queue and dashboards).
- Money formatting: `components/hms/money.ts` (Indian digit grouping, integer paise).
- Existing screens stay as they are: ward screen, outstanding balances, expiry report, refund list.
- Counts come straight from the same tables the screens use; nothing is copied into a reporting table.

## Code

`app/Services/Reports/DailyReports.php` (the numbers), `app/Http/Controllers/Reports/ReportController.php` (filters and
validation), `routes/reports.php`, `resources/js/pages/hms/reports/Reports.vue`.
Tests: `tests/Feature/Reports/DailyReportsTest.php` (IST day boundary, other branch excluded, each report, permissions,
audit, filter validation, no patient details).

## Not included

CSV/PDF export, charts, per-doctor or per-ward breakdowns, month-end closing, GST, insurance. Ranges are capped at 31 days
so a report stays quick on shared hosting.
