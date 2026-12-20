# Audit trail and log hygiene

This covers the append-only, hash-chained `audit_logs` table and the rules for application logs. The locked rules are in `docs/DECISIONS.md` (Audit, Logs, Data).

## Recording an audit entry

```php
use App\Support\Facades\Audit;

audit()->record('patient.duplicate_override', $patient, $request->input('override_reason'), [
    'matched_patient_id' => $existing->id,
]);

audit('patient.created', $patient);                    // helper shorthand
Audit::record('refund.issued', ['refund', $refund->id], $reason, ['invoice_id' => $invoice->id]);
```

Signature: `record(string $action, Model|array|null $entity = null, ?string $reason = null, array $metadata = [], ?int $userId = null): AuditLog`

- `$entity` is an Eloquent model (its morph class and key are stored) or `[type, id]`.
- `$reason` is the user's justification for overrides, refunds and cancellations. Phone numbers, emails and Aadhaar-like numbers in it are masked, and it is cut to 500 characters. Ask users for a short reason, not clinical text.
- The user, branch, IP and a SHA-256 of the user agent come from the current request. You do not pass them. `$userId` is only for auth events, which fire before the guard knows the user.
- The branch comes from `AuditLogger::resolveBranchUsing(fn ($request, $user) => ...)` once the branch/RBAC layer registers a resolver. Until then it falls back to the request attribute `branch_id`, then the session `branch_id`, then `current_branch_id` or `branch_id` on the user.
- Call it inside the same DB transaction as the change. If the transaction rolls back, the audit row rolls back with it. An audit row can therefore only exist for a change that was committed.
- An invalid action or unsafe metadata throws `InvalidAuditEntry`. This is meant to fail loudly in development.

### Sensitive record views (middleware)

```php
Route::get('/patients/{patient}', ShowPatient::class)->middleware('audit.access:patient.viewed');
Route::get('/patients/{patient}/labs/{result}', ...)->middleware('audit.access:lab.result.viewed,result');
```

`audit.access:{action}[,{routeParameter}]` records an entry only for a 2xx response. The entity is the named route-model-bound parameter, or the first bound model if none is named. Metadata holds only the route name and HTTP method. The request body, query string and headers are never read.

### Auth events (automatic)

| Action | When | Metadata |
| --- | --- | --- |
| `auth.login` | Login event | `guard`, `remember` |
| `auth.logout` | Logout event | `guard` |
| `auth.failed` | Failed login | `guard`, `email_hash`, `known_user` |
| `auth.lockout` | Rate limiter lockout | `email_hash` |

`email_hash` is an HMAC-SHA256 of the trimmed, lower-cased email. The key is `AUDIT_IDENTIFIER_HASH_KEY`, or `APP_KEY` if that is not set. Use `audit()->hashIdentifier($email)` to look up a person's attempts. Passwords are never read.

## Action naming

Use `module.event` or `module.sub.event`: lower case, dot separated, `[a-z0-9_]` segments, at most 100 characters. Use a past-tense verb for the event.

- `patient.viewed`, `patient.created`, `patient.updated`, `patient.duplicate_override`
- `encounter.note.signed`, `encounter.note.addendum_added`, `appointment.cancelled`
- `lab.result.entered`, `lab.result.approved`, `lab.result.released` (the treating doctor released it to the patient portal)
- `refund.requested`, `refund.approved`, `refund.issued`
- `user.created`, `user.deactivated`, `user.role_changed`
- `auth.login`, `auth.logout`, `auth.failed`, `auth.lockout`
- `patient_portal.code_sent`, `patient_portal.signed_in`, `patient_portal.link_approved`, `patient_portal.document_opened` (full list in `docs/patient-portal.md`). Actions taken by a patient in the portal are written with `AuditLogger::recordForPatient()`: `user_id` is empty and `patient_account_id` is in the metadata.

Per `DECISIONS.md`, these are always audited: chart opens (`*.viewed`), creates, edits, cancels, approvals, releases of lab results to patients and refunds.

## What may go in metadata

**Allowed:** record IDs, UHIDs, codes, enum values, booleans, counts, hashes, and the NAMES of changed fields, for example `['fields' => ['mobile', 'address']]`.

**Never allowed:** names, mobile or phone numbers, emails, dates of birth, addresses, Aadhaar or ABHA numbers, clinical text (notes, diagnosis, complaint, results), passwords, tokens, request bodies, or before/after field VALUES.

The guard rejects:

- any key whose snake_case segments include name, mobile, phone, email, dob, birth, address, aadhaar, abha, note(s), diagnosis, complaint, password, token or secret. Keys ending in `_hash` are exempt.
- any string value that is not identifier-like (`[A-Za-z0-9_.:/#-]`, up to 128 characters).
- any string value that looks like a phone number, email or Aadhaar number.
- objects, and nesting deeper than 3 levels.

## Tamper evidence

- `hash = sha256(prev_hash . canonical_json(row))`. The canonical JSON has the columns other than `id`/`hash`, sorted keys, and every value as a string or null. The first row's `prev_hash` is 64 zeros.
- Writers serialise on the single `audit_chain_heads` row. Each writer first UPDATEs the row, which takes the write lock on MySQL, MariaDB and SQLite. It then re-reads the row `FOR UPDATE`, inserts the new row and advances the head. A long business transaction holds this lock until it commits, so keep audited transactions short.
- `App\Models\AuditLog` is read-only. Save, update, delete, truncate and every Eloquent mass write throw `AppendOnlyViolation`. The query builder (`DB::table('audit_logs')`) can still write, and so can anyone with DB credentials. Hostinger gives the app one all-powerful DB user, so tamper EVIDENCE is the control, not prevention.
- `php artisan audit:verify` walks the chain. It exits 1 and prints the first broken row id when a row was edited, deleted, re-ordered or forged, or when rows were cut from the end (checked against the head row). It runs daily at 01:30 UTC.
- `php artisan audit:export {date?}` writes that UTC day as `storage/app/audit-exports/audit-YYYY-MM-DD.jsonl.gz` (default: yesterday). It runs daily at 01:45 UTC. Rows are exported exactly as stored, so an off-site copy can be re-verified. **Copy these files off the host.** Someone with DB and `.env` access could rewrite the whole chain consistently, and the off-site exports, plus the head hash printed by `audit:verify`, are what expose that.

## Application logs

Every channel in `config/logging.php` has the `App\Logging\UseRedaction` tap, which installs the `App\Logging\RedactSensitiveData` Monolog processor. If you add a channel, add the tap too. A test fails otherwise. The processor:

- replaces `context`/`extra` values under sensitive keys (same key list as above, any naming style) with `[REDACTED]`. Models passed as context are converted to arrays and scrubbed.
- masks Indian mobile numbers (`+91`/`0` prefixes and `5+5` grouping included), emails and 12-digit Aadhaar-like numbers in the message and in every string value, as `[MOBILE]`, `[EMAIL]`, `[AADHAAR]`.
- rewrites exception messages. `QueryException` loses its bound values (only `?` placeholders stay), and MySQL's `Duplicate entry '...'` literals are blanked.

The redactor is a safety net, not permission. Still log IDs only: `Log::info('Patient registered', ['patient_id' => $patient->id])`.

Exceptions: Laravel's default report context is only `userId` and never request input, so do not add `context()` methods that return input. `AuditServiceProvider` also adds sensitive fields to the exception handler's `dontFlash` list.

### Production settings

- `APP_DEBUG=false` in production, always. The debug error page shows request input, headers and environment. The app logs a critical message on every boot if debug is on in production.
- `LOG_LEVEL=warning` or higher, and `LOG_STACK=daily` with `LOG_DAILY_DAYS` set to fit your retention policy.
