<?php

namespace App\Services\Audit;

use App\Models\PatientAccount;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;

/**
 * Records auth.login / auth.logout / auth.failed / auth.lockout.
 *
 * The attempted email is stored only as a salted hash (metadata.email_hash);
 * passwords and other credentials are never read.
 *
 * Patient portal sign-ins (guard `patient`) are not staff logins: they are
 * recorded as patient_portal.signed_in / signed_out with user_id NULL and the
 * account in metadata, so a patient account id is never read as a staff user id.
 */
final class AuthEventAuditor
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, [self::class, 'onLogin']);
        $events->listen(Logout::class, [self::class, 'onLogout']);
        $events->listen(Failed::class, [self::class, 'onFailed']);
        $events->listen(Lockout::class, [self::class, 'onLockout']);
    }

    public function onLogin(Login $event): void
    {
        if ($event->user instanceof PatientAccount) {
            $this->audit->recordForPatient('patient_portal.signed_in', $event->user, (int) $event->user->id, metadata: [
                'guard' => $event->guard,
            ]);

            return;
        }

        $this->audit->record('auth.login', $this->userRef($event->user), metadata: [
            'guard' => $event->guard,
            'remember' => $event->remember,
        ], userId: $this->userId($event->user));
    }

    public function onLogout(Logout $event): void
    {
        if ($event->user instanceof PatientAccount) {
            $this->audit->recordForPatient('patient_portal.signed_out', $event->user, (int) $event->user->id, metadata: [
                'guard' => $event->guard,
            ]);

            return;
        }

        $this->audit->record('auth.logout', $this->userRef($event->user), metadata: [
            'guard' => $event->guard,
        ], userId: $this->userId($event->user));
    }

    public function onFailed(Failed $event): void
    {
        $this->audit->record('auth.failed', $this->userRef($event->user), metadata: array_filter([
            'guard' => $event->guard,
            'email_hash' => $this->emailHash($event->credentials['email'] ?? null),
            'known_user' => $event->user !== null,
        ], fn ($v) => $v !== null));
    }

    public function onLockout(Lockout $event): void
    {
        $this->audit->record('auth.lockout', metadata: array_filter([
            'email_hash' => $this->emailHash($event->request->input('email')),
        ], fn ($v) => $v !== null));
    }

    private function emailHash(mixed $email): ?string
    {
        return is_string($email) && $email !== '' ? $this->audit->hashIdentifier($email) : null;
    }

    private function userRef(?Authenticatable $user): ?Model
    {
        return $user instanceof Model ? $user : null;
    }

    private function userId(?Authenticatable $user): ?int
    {
        $id = $user?->getAuthIdentifier();

        return is_numeric($id) ? (int) $id : null;
    }
}
