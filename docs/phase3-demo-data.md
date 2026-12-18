# Phase 3 demo data (synthetic)

Everything here is invented. Run `php artisan db:seed` (or the seeders below). Demo seeders refuse to run when `APP_ENV=production`.

| Seeder                | What it does                                                                                                                                                                                                                  |
| --------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `PriceListSeeder`     | Placeholder prices in paise per active branch: consultation Rs 300 default, Rs 500 for `doctor@example.test`, and a price for every lab test (e.g. HbA1c Rs 600, CBC components Rs 100-150). Re-running resets them to these values. |
| `PharmacyStockSeeder` | 1-3 batches for every catalogue medicine, each with a matching `receipt` ledger row (ledger sum = on hand), received by `pharmacy@example.test`. Existing batches are never touched on re-run.                                  |
| `Phase3DemoSeeder`    | Dispensings and invoices on the Phase 2 demo prescriptions and encounters. Skips with a message if Phase 1/2 demo data or demo users are missing, or if demo invoices already exist.                                           |

Stock edge cases: Ciprofloxacin 500 mg is low (12 units); Azithromycin has a batch expiring 20 days after seeding; Ibuprofen 400 mg has an expired batch with 40 units; Doxycycline has an inactive batch.

Demo dispensings (FEFO, stock and `dispense` ledger rows decremented): the first demo prescription is dispensed in full; the second only partly (6 units of its first medicine).

Demo invoices (numbers `INV/{FY}/{NNNNNN}`, receipts `RCT/{FY}/{NNNNNN}`, FY = Indian April-March start year):

1. draft (consultation + dispensed medicines)
2. issued, unpaid (consultation + partly dispensed medicine)
3. issued, partly paid (Rs 200 cash)
4. issued, fully paid with a discount, over two payments (cash + UPI)
5. issued, paid by card, refund of Rs 100 requested by `billing@`, awaiting approval
6. issued, paid by card, refund of Rs 50 requested by `billing@` and approved by `admin@`

Seeded rows are written with models, not the Phase 3 services, so no audit rows exist for them. Billing rows for medicines and labs link to their sources like real invoices do.
