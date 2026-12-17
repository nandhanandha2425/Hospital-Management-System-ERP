# Account security: first-login password and two-factor

Two gates sit in front of every signed-in page. Both are enforced on the server by
`App\Http\Middleware\EnforceAccountSecurity` (web middleware group), so no route needs to opt in.

## 1. Temporary password, changed at first login

- An administrator creates an account (`/admin/users`). The system generates a password and shows it
  once. The account is flagged `must_change_password`.
- Until the user sets their own password, only `settings/password` and logout work. JSON endpoints answer 403.
- Changing it (`PUT /settings/password`) needs the current (temporary) password, a new one that differs from
  it, and clears the flag. Audit action: `user.password_changed` with `first_login: true|false`.

## 2. Two-factor (TOTP) for doctor, billing and admin

Roles come from `config/permissions.php` → `two_factor_roles`.

1. **Enrol** (`/two-factor/setup`): QR code plus a typed key for any authenticator app. The user confirms with
   a first code, then sees 8 recovery codes **once**. The secret is encrypted at rest; recovery codes are
   stored as hashes and each works once.
2. **Challenge** (`/two-factor/challenge`): once per session, before any other page. A time code works once
   (replay protection through `two_factor_last_step`). 5 wrong tries lock the user out for a minute.
3. **Lost phone:** another administrator opens the user's edit page and presses "Reset two-factor" with a
   reason. That signs the user out of every session and they enrol again at next login. Administrators
   cannot reset their own.

### Audit actions
`auth.two_factor_enabled`, `auth.two_factor_enrol_failed`, `auth.two_factor_passed`, `auth.two_factor_failed`,
`auth.two_factor_locked`, `auth.recovery_code_used` (with how many are left), `user.two_factor_reset` (with the reason),
`user.password_changed`. Secrets, codes and recovery codes are never written to the audit log or the application log.

### Switching it off for demos
`HMS_ENFORCE_TWO_FACTOR=false` in `.env` skips the second step for local demos and the automated suite.
**It is ignored in production:** with `APP_ENV=production` the second step is always required.

## Known limits
- Recovery codes are shown only at enrolment. There is no "regenerate" screen yet; an administrator reset
  starts enrolment over and issues new ones.
- No forgotten-password email flow is wired up (no mail service yet). An administrator cannot yet issue a new
  temporary password to an existing account; create a new account or ask for that feature.
