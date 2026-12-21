# Patient portal

A mobile-first website where patients sign in with their mobile number, book OPD
appointments, and see their own released reports, prescriptions and bills. It runs
inside the same Laravel app as the staff ERP but is a separate world: its own
login guard, its own accounts table, and no staff roles or permissions.

| Who | Where |
| --- | --- |
| Patients | `/patient` (dashboard), `/patient/sign-in`, `/patient/help` |
| Reception | Sidebar **Online sign-ups** (`/reception/online-sign-ups`), plus the usual Appointments list and OPD desk |
| Developers (local and testing only) | `/dev/sms`, the fake SMS inbox |

Out of scope for now: online payments, family accounts (one account per mobile
number, adults only), self-service cancel or reschedule, appointment reminders,
WhatsApp.

## Sign-up and sign-in

1. The patient enters a 10-digit Indian mobile number. We send a 6-digit code by SMS.
2. A correct code signs an existing account in. For a new number, the patient
   enters their name, date of birth, gender and branch, and confirms the details
   are their own. They have 30 minutes after verifying the code to finish.
3. Future sign-ins use the same mobile number and a new code. There are no passwords.

Code rules (`config/hms.php` → `patient_portal`):

| Rule | Default |
| --- | --- |
| Code length and life | 6 digits, 10 minutes |
| Wrong tries per code | 5, each claimed atomically, so parallel guesses cannot exceed the limit |
| Wait before asking for another code | 60 seconds |
| Codes per mobile number per hour | 5 |
| Codes per IP address per hour | 20 (all numbers together) |
| Sign-in form submissions per IP | 10 a minute |

Codes are stored as an HMAC (keyed with `APP_KEY`), never in plain text. Only the
newest code for a number works. Rows older than a day are pruned daily
(`model:prune`). Messages for patients are plain: "That code is not right. You have
4 more tries.", "This code has expired. Tap "Send a new code"..."

**Need help?** is in the header of every portal page and as a card on the sign-in
page, with the help desk number and hours (`HMS_PORTAL_HELP_PHONE`,
`HMS_PORTAL_HELP_HOURS`). Set the real number before any real use.

## Matching to existing records (never by phone number alone)

Sign-up runs the same duplicate check Reception uses at the desk
(`DuplicateDetector`, per branch). A mobile number alone never matches, because
families share phones.

- **No similar record:** a new patient record and UHID are created at once
  (`registered_via = patient_portal`, `created_by` empty) and linked to the account.
- **Any similar record:** nothing is linked and no history is shown. The sign-up
  waits in **Online sign-ups** for Reception. The patient sees "We are confirming your
  details" and can look at doctors and times but cannot book yet.

Reception (`patients.portal.verify`, receptionist role, own branches only) opens
the sign-up, calls the patient or checks photo ID at the desk, and chooses one of:

| Choice | Result |
| --- | --- |
| This is the same person: link | Links the account to that record. Only a listed candidate can be chosen, and a record already linked to another account is refused. |
| Different person: create a new record | Creates a new record with a recorded override reason (same rule as the desk). |
| Cannot confirm: do not link | Rejects with a reason. The patient is asked to visit Reception with ID. |

Every choice is audited with the receptionist's name. A new record or a rejection
also needs a reason of at least 10 characters (as at the desk, picking the existing
record needs none).

## Booking

Choose doctor → pick time → review and confirm.

- Doctors can be found by name, specialty and branch. Each shows its earliest free
  time in the next 14 days (`HMS_PORTAL_SEARCH_DAYS`).
- Availability is the same `SlotGenerator` Reception uses. Booking goes through
  `AppointmentService::bookOnline`, which shares the staff path's slot lock (the
  unique `slot_lock` column). So a slot can never be double-booked across Reception
  and the portal, even by simultaneous requests.
- If the slot was just taken, the patient sees "Sorry, that time was just booked by
  someone else" and the times reload.
- Limits: 3 upcoming online bookings per patient (`HMS_PORTAL_MAX_UPCOMING`), one per
  doctor per day. The visit type is a follow-up when the patient has a completed
  visit with that doctor, otherwise a new visit.
- The booking appears in Reception's Appointments list and OPD desk with an
  **Online** tag. Reception checks the patient in and issues the queue token on
  arrival, exactly as for phone bookings. The patient's dashboard then shows the token.
- Reference shown to the patient: `APT-` plus the 6-digit appointment number.
- To cancel or change, the patient calls Reception (shown on every booking).

## What a patient can see

Only their own records, and only what has been released:

| Section | Shown | Never shown |
| --- | --- | --- |
| My appointments | upcoming and past bookings for the linked record | other patients' bookings |
| Reports & prescriptions | prescriptions that are signed and active, and lab results the lab approved **and the treating or covering doctor released** | unsigned or cancelled prescriptions, results not yet approved or not yet released (critical ones too), superseded results, lab comments, clinical notes, consultation notes, diagnoses |
| Bills & receipts | issued (or cancelled) invoices, their receipts and the balance to pay | draft invoices |
| My profile | name, verified mobile, UHID and branch | |

Documents open as print pages, which the phone can print or save as PDF. Every
document (prescription, lab report, bill, receipt) opens at the phone's own width
with a full-size Print button. Below 512 px wide, the tables become labelled lines,
so nothing is cut off at the side:
- prescription: each medicine, then Dose, Frequency, Duration, Route, Instructions;
- lab report: each test, then Result, Unit, Reference range, Flag;
- bill: "1. Description", then Qty, Unit price, Amount; the totals as two columns;
  each payment as Receipt, Date, Method, Amount.

The receipt already fits. Printing always uses the tables, unchanged; staff print
the same pages.

A lab result reaches the patient in two separate steps (docs/lab-results.md,
"Release to the patient"): a second lab technician approves it, which shows it to
doctors only; then the treating or covering doctor presses **Release to patient**, which shows
it in the portal. Critical results follow the same rule. The release is stored on
that exact version (who and when) and audited. A correction is a new version.
From the moment the lab starts correcting a released result until the doctor
releases the correction, Records and the report show the test as "Being updated.
Your doctor will share the new result." with neither value, and the report
cannot be printed (Print is off; the print view holds only a notice). The new
value then shows as **Corrected result**, with the date and time the earlier
result was released; the lab's reason for the correction is never shown. If the
approver sends the correction back, the earlier result shows again. Results approved before this step existed
stay hidden until a doctor releases them. The list and the report link use the
same rule, so a report link opened directly is "not found" until its release.

## Security and privacy

- **Separate identity.** Patients use the `patient` guard (`patient_accounts`).
  A patient session cannot open staff pages, and a staff session is not a patient
  session. Signing in as one signs the other out in that browser.
- **Ownership on the server, on every request.** Portal code never trusts an ID
  from the URL. Every query is limited to the patient IDs the signed-in account is
  actively linked to (`PatientAccount::ownedPatientIds()`). Anything else returns
  the same "not found" page, so the portal does not reveal whether a record exists.
  A pending or rejected link shows nothing.
- **Shared phones.** Signed-in pages and documents are sent with
  `Cache-Control: no-store`. Inertia encrypts them in the browser history, and every
  sign-in, sign-out and staff sign-in clears that history. So after signing out,
  the Back button shows the sign-in page, not the previous person's data. Encryption
  needs HTTPS or localhost; on plain HTTP the browser falls back to unencrypted
  history (Inertia logs a warning).
- **Suspending an account** (`patient_accounts.status = suspended`) signs the patient
  out on their next request.
- **No patient data in logs.** Mobile numbers appear in audit metadata only as an
  HMAC (`mobile_hash`) and in the fake SMS inbox only masked (`98XXXX1234`).
  Names, dates of birth and codes are never logged.

## Audit actions

Patient actions have no staff `user_id`. They carry `patient_account_id` in metadata.

| Action | By | Metadata |
| --- | --- | --- |
| `patient_portal.code_sent` | anyone | `mobile_hash` |
| `patient_portal.code_failed` | anyone | `mobile_hash`, `failure` (wrong, expired, locked, no_code) |
| `patient_portal.account_created` | patient | `patient_account_id` |
| `patient.created` | patient | `registered_via`, `patient_account_id` |
| `patient_portal.linked` | patient | `outcome` (created_new), `patient_id` |
| `patient_portal.sent_to_reception` | patient | `match_count`, `tiers` |
| `patient_portal.signed_in`, `patient_portal.signed_out` | patient | `guard` |
| `appointment.created` | patient | `source` (patient_portal), `patient_id`, `doctor_id`, `visit_type`, `slot_start` |
| `patient_portal.document_opened` | patient | entity is the document type and id |
| `patient_portal.signup_viewed` | Reception | `candidate_count` |
| `patient_portal.link_approved` | Reception | `outcome` (linked_existing or new_record_by_reception), `patient_id`; the reason for a new record |
| `patient_portal.link_rejected` | Reception | reason |
| `lab.result.released` | treating or covering doctor | `lab_order_item_id`, `lab_order_id`, `version`, `approved_by`, `released_by` (docs/lab-results.md) |

## Settings

| `.env` key | Meaning | Default |
| --- | --- | --- |
| `HMS_SMS_DRIVER` | `disabled`, or `fake` (local, testing and staging only) | `disabled` |
| `HMS_SMS_SENDER_ID`, `HMS_SMS_DLT_ENTITY_ID`, `HMS_SMS_DLT_TEMPLATE_ID` | for a real provider | empty |
| `HMS_PORTAL_HELP_PHONE`, `HMS_PORTAL_HELP_HOURS` | help desk shown to patients | synthetic number |
| `HMS_PORTAL_CODE_TTL_MINUTES`, `HMS_PORTAL_CODE_MAX_ATTEMPTS`, `HMS_PORTAL_CODE_RESEND_SECONDS`, `HMS_PORTAL_CODES_PER_HOUR`, `HMS_PORTAL_CODES_PER_IP_PER_HOUR` | code rules | 10, 5, 60, 5, 20 |
| `HMS_PORTAL_SEARCH_DAYS`, `HMS_PORTAL_MAX_UPCOMING` | booking | 14, 3 |

With `HMS_SMS_DRIVER=disabled` (the production default) the portal still loads, but
sending a code says "Online sign-in is not available right now. Please call or visit
Reception to book." The fake driver is refused in production even if configured.

## Testing locally

- Set `HMS_SMS_DRIVER=fake` in `.env`. Codes are written to
  `storage/app/private/fake-sms/outbox.jsonl` (newest 50, masked numbers) and shown
  at `/dev/sms`, which exists only when `APP_ENV` is `local` or `testing`.
- Use synthetic numbers such as `90000 12345`. No SMS is ever sent by the fake driver.
- Automated tests: `tests/Feature/PatientPortal` (sign-up and codes, record matching,
  booking and races, privacy between patients).

## Connecting a real SMS provider (India)

Needed before patients can sign in on a live site:

1. **DLT registration** (TRAI rules) on an operator's DLT portal (Jio, Airtel, Vi,
   BSNL and others): register the hospital as a Principal Entity and get the **Entity ID**.
2. Register a 6-letter **sender ID (header)** for service messages, for example `HSPTAL`.
3. Register the **OTP content template** in the service-implicit category, matching our
   message exactly, with variables for the code and app name:
   `{#var#} is your sign-in code for the {#var#} patient portal. It expires in 10 minutes. Do not share it with anyone.`
   (or with the hospital name written in, if `APP_NAME` will not change). Note its
   **Template ID**. If the code life (`HMS_PORTAL_CODE_TTL_MINUTES`) changes, the
   template must be registered again.
4. Pick an SMS provider that supports Indian DLT (for example MSG91, Gupshup or
   Kaleyra) and create an **API key**.
5. Code change (small): add a class implementing `App\Services\PatientPortal\Sms\SmsSender`
   that posts to the provider with the sender ID, Entity ID and Template ID, with a
   short timeout. It must throw `SmsUnavailable` on any failure and never log the
   message or the full number. Bind it in `PatientPortalServiceProvider` for a new
   driver name, and add its API key to `config/hms.php` → `sms`.
6. Set `HMS_SMS_DRIVER`, `HMS_SMS_SENDER_ID`, `HMS_SMS_DLT_ENTITY_ID`,
   `HMS_SMS_DLT_TEMPLATE_ID` and the API key in the server's `.env`, and set the real
   help desk number. Test on staging with a staff member's own phone before go-live.

Optional: to let Android Chrome fill the code in automatically (WebOTP), the
template's last line must be `@your-domain #{#var#}`. That needs the final domain
and is a separate template change.
