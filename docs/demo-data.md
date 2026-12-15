# Phase 1 demo data

> **Warning: all demo data is synthetic.** Names, mobiles and accounts are invented. The mobiles are in the fake range `90000 00000` to `90000 99999` and the staff emails end in `@example.test`. Never mix this data with real patients, never import real records into a demo database, and never run the seeder against a database that holds real patient data. The seeder refuses production, but that guard does not stop a demo run on a staging copy of real data.

## How to run

```bash
php artisan db:seed --class=Phase1DemoSeeder
```

`php artisan db:seed` (the full seeder) also calls it, after the roles, `BR1` and the demo users are created.

What happens on a run:

1. Refuses with an exception when `APP_ENV=production`.
2. If demo patients already exist (mobiles in the fake range), it prints "nothing to do" and exits. Running it twice does not duplicate anything.
3. If non-demo patients exist, it refuses. Set `HMS_DEMO_FORCE=1` to add the demo data alongside them. UHIDs then continue after the highest existing number on `BR1`, and existing records are not touched.
4. Ensures branch `BR1`. If any of the eight `DemoUsersSeeder` accounts is missing, it runs `DemoUsersSeeder`. Note that this re-randomises passwords for accounts that already exist, so the new passwords are printed once to the console.
5. Creates the three extra demo doctors (see below) and writes everything in one transaction.

Demo passwords are random and printed once to the console. They are never stored in plain text or logged.

## What gets seeded

| Item | Count | Notes |
| --- | --- | --- |
| Branch | 1 | `BR1` (created if missing) |
| Staff | 8 + 3 | Existing `DemoUsersSeeder` accounts are reused. Three doctors are added (see below). |
| Doctors | 4 | One per department, see the table below |
| Doctor schedules | 48 | Mon to Sat, 09:00 to 13:00 and 16:00 to 19:00, 15-minute slots, per doctor |
| Patients | 60 | UHIDs `BR1-000001` to `BR1-000060` on a fresh database |
| Appointments (today) | 47 | 37 booked, 8 checked in, 1 no-show, 1 cancelled (with reason) |
| Encounters (today) | 10 | 8 from appointments, 2 walk-ins, tokens 1 to n per doctor |
| Vitals | 7 rows | Entered by the receptionist and nurse demo users. One reading is corrected: the old row is kept and points at the new one through `superseded_by_id`. |

Doctors and departments:

| Department | Account | Name in the UI |
| --- | --- | --- |
| General Medicine | `doctor@example.test` | Demo Doctor (from `DemoUsersSeeder`) |
| Paediatrics | `paediatrics.doctor@example.test` | Demo Doctor (Paediatrics) |
| Orthopaedics | `orthopaedics.doctor@example.test` | Demo Doctor (Orthopaedics) |
| Gynaecology | `gynaecology.doctor@example.test` | Demo Doctor (Gynaecology) |

There is no department column on `users`, so the department is only in the name and in this table.

Today's OPD uses the same slot windows on every day of the week, including Sunday, so the demo always has a queue. The schedule rows themselves are Mon to Sat only.

Patient mix: 9 minors with a guardian, 2 patients with an approximate age and no DOB (no dedup key), and the rest with a DOB. Patients 10 to 59 (roster order) are used for today's OPD. Patients 1 to 10 are the duplicate and family cases below, and they are kept out of today's queue.

Columns the seeder fills directly: `name_normalized` is lowercase and trimmed. `name_phonetic` stays NULL unless `App\Services\Patients\NameNormalizer::phonetic()` exists. `dedup_key` uses the same recipe as the patients service, and is NULL for patients without a DOB. `UHID` counters are set so the next UHID is `BR1-000061`.

## Duplicate demo cheat sheet

Open "new patient" and enter the details of the existing record to see the duplicate warning.

| Case | Records (UHID) | Name | DOB | Gender | Mobile | What to show |
| --- | --- | --- | --- | --- | --- | --- |
| Spelling variant | `BR1-000001` | Sunita Verma | 1984-06-12 | Female | 9000010001 | Same DOB, gender and mobile, different normalised name. The exact check (normalised name + DOB + gender) does not match; the warning depends on the phonetic check, which needs a `NameNormalizer` (see above). |
| Spelling variant | `BR1-000002` | Sunita Varma | 1984-06-12 | Female | 9000010001 | As above. |
| Spelling variant | `BR1-000003` | Mohammed Irfan Khan | 1990-02-03 | Male | 9000010003 | Mohammed/Muhammad variant. |
| Spelling variant | `BR1-000004` | Muhammad Irfan Khan | 1990-02-03 | Male | 9000010003 | As above. |
| Spelling variant | `BR1-000005` | Deepak Chandrasekar | 1979-09-21 | Male | 9000010005 | Long surname variant. |
| Spelling variant | `BR1-000006` | Deepak Chandrasekaran | 1979-09-21 | Male | 9000010005 | As above. |
| Family (must NOT warn) | `BR1-000007` | Rajesh Patel | 1981-04-07 | Male | 9000010007 | Spouse. Shares a mobile with `BR1-000008` but has a different name. A shared mobile never decides identity alone. |
| Family (must NOT warn) | `BR1-000008` | Nisha Patel | 1984-11-30 | Female | 9000010007 | As above. |
| Family (must NOT warn) | `BR1-000009` | Mahesh Nair | 1972-05-16 | Male | 9000010009 | Father. |
| Family (must NOT warn) | `BR1-000010` | Kiran Nair | 2014-10-02 | Female | 9000010009 | Minor (12), guardian Mahesh Nair (father), shares the father's mobile. |

Exact duplicates (same name, DOB, gender and mobile) are not seeded on purpose. The service would block them, so creating one by hand is the way to test the hard block.

## Invariants the seeder keeps

- Tokens are unique per doctor per day and run 1 to n with no gaps. `token_counters` holds the last number for each doctor.
- `slot_lock` is `"{doctor_id}|{slot_start UTC Y-m-d H:i:s}"` on booked and checked-in appointments, and NULL on cancelled and no-show appointments.
- Each encounter from an appointment points at a checked-in appointment with the same patient and doctor.
- Every row carries the `BR1` `branch_id`, and each encounter's patient is in the same branch.
- Every mobile is in `90000 00000` to `90000 99999`. Every user email ends in `.test`.

## Tests

```bash
./vendor/bin/pest tests/Feature/Phase1/DemoSeederTest.php
```

These cover: refusal in production, refusal over non-demo patients and the `HMS_DEMO_FORCE` override, the expected counts, the invariants above, the duplicate and family markers, fake mobiles and synthetic emails, and idempotency (a second run leaves every table unchanged).

## Source

- `database/seeders/Phase1DemoSeeder.php`: the seeder and today's OPD plan
- `database/seeders/Support/DemoRoster.php`: the 60 patients and the duplicate pairs
- `database/seeders/Support/DemoStaff.php`: the three extra doctor accounts
