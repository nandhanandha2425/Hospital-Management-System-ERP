# Phase 2 catalogue and demo data

All of this is **synthetic**. Nothing here is real patient data, and the
reference ranges are generic adult placeholders the lab head must confirm
before real use.

## Commands

```bash
php artisan db:seed --class=LabTestSeeder      # ~40 lab tests, every active branch
php artisan db:seed --class=MedicineSeeder     # ~60 medicines, every active branch
php artisan db:seed --class=Phase2DemoSeeder   # demo prescriptions, lab orders, results
php artisan db:seed                            # everything (refuses in production)
```

`LabTestSeeder` and `MedicineSeeder` are idempotent (keyed by branch + code, or
branch + name + strength + form), safe to re-run, and safe in production as
catalogue loads (after the ranges are reviewed). `Phase2DemoSeeder` refuses to
run when `APP_ENV=production`.

## What the demo seeder creates

It needs the Phase 1 demo (`DemoUsersSeeder`, `Phase1DemoSeeder`) and skips with
a message if it is missing. It uses 5 demo OPD encounters and creates:

- 3 prescriptions: one on a draft consultation, one signed, one cancelled.
- 5 lab orders covering every item status: `ordered`, `ordered` after one
  sample rejection (`rejection_count = 1`), `collected`, `received`, `entered`,
  `approved`. Collected samples carry accession numbers `LBR1-yymmdd-NNNN`.
- Results entered by `lab@example.test` and approved by `senior.lab@example.test`
  (never the same person), including a critical value and a normal one.

Running it again does nothing once the demo orders exist. It writes through
models only and does not call the Phase 2 services, so no audit rows are written
for the seeded rows.
