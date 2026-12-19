<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Support\SensitiveData;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Appends entries to the hash-chained audit trail.
 *
 *   audit()->record('patient.duplicate_override', $patient, $reason, ['matched_patient_id' => 12]);
 *
 * Concurrency: each write runs in a transaction that first UPDATEs the single
 * audit_chain_heads row (an exclusive write lock on MySQL/MariaDB and SQLite
 * alike), then re-reads it with lockForUpdate (a locking read, so MySQL's
 * REPEATABLE READ snapshot cannot hand us a stale tip), inserts the row and
 * moves the head. Two writers therefore can never chain off the same hash.
 */
class AuditLogger
{
    private const ACTION_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';

    private const HEAD_ID = 1;

    private ?string $connectionName = null;

    /** @var (Closure(Request|null, mixed): (int|null))|null */
    private static ?Closure $branchResolver = null;

    public function __construct(
        private readonly Application $app,
        private readonly DatabaseManager $db,
    ) {}

    /**
     * Let the branch/RBAC layer tell the logger which branch the current
     * request acts on. The closure receives (?Request $request, ?Authenticatable $user).
     */
    public static function resolveBranchUsing(?Closure $resolver): void
    {
        self::$branchResolver = $resolver;
    }

    /** A copy of the logger that writes through another DB connection. */
    public function usingConnection(?string $name): static
    {
        $clone = clone $this;
        $clone->connectionName = $name;

        return $clone;
    }

    /**
     * Record an audit entry.
     *
     * @param  string  $action  dotted, lower-case event name, e.g. `patient.viewed`
     * @param  Model|array{0: string, 1: int|string|null}|null  $entity  the record acted on, or [type, id]
     * @param  string|null  $reason  user-given justification (overrides, refunds); masked for phone/email/Aadhaar
     * @param  array<string, mixed>  $metadata  IDs, flags, counts and field NAMES only, never values
     * @param  int|null  $userId  override the acting user (e.g. during the Login event, before the guard is set)
     */
    public function record(
        string $action,
        Model|array|null $entity = null,
        ?string $reason = null,
        array $metadata = [],
        ?int $userId = null,
    ): AuditLog {
        $request = $this->currentRequest();
        $user = Auth::user();

        return $this->write(
            $action,
            $entity,
            $reason,
            $metadata,
            $userId ?? $this->intOrNull($user?->getAuthIdentifier()),
            $this->resolveBranch($request, $user),
            $request,
        );
    }

    /**
     * Record something a patient did through the patient portal (signed in,
     * booked, opened a report). Patients are not staff: `user_id` stays NULL and
     * `metadata.patient_account_id` names the portal account.
     *
     * @param  Model|array{0: string, 1: int|string|null}|null  $entity
     * @param  array<string, mixed>  $metadata  IDs and flags only, as for record()
     */
    public function recordForPatient(
        string $action,
        Model|array|null $entity,
        int $patientAccountId,
        ?int $branchId = null,
        array $metadata = [],
    ): AuditLog {
        return $this->write(
            $action,
            $entity,
            null,
            ['patient_account_id' => $patientAccountId, ...$metadata],
            null,
            $branchId,
            $this->currentRequest(),
        );
    }

    /** @param  array<string, mixed>  $metadata */
    private function write(
        string $action,
        Model|array|null $entity,
        ?string $reason,
        array $metadata,
        ?int $userId,
        ?int $branchId,
        ?Request $request,
    ): AuditLog {
        if (! preg_match(self::ACTION_PATTERN, $action) || strlen($action) > 100) {
            throw new InvalidAuditEntry("Invalid audit action '{$action}'. Use dotted lower-case names like 'patient.viewed'.");
        }

        MetadataGuard::assertSafe($metadata);

        [$entityType, $entityId] = $this->entityRef($entity);

        $row = [
            'occurred_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            'user_id' => $userId,
            'branch_id' => $branchId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'reason' => $this->cleanReason($reason),
            'ip' => $request?->ip(),
            'user_agent_hash' => ($ua = $request?->userAgent()) ? hash('sha256', $ua) : null,
            'metadata' => AuditHasher::encodeMetadata($metadata),
        ];

        $id = $this->connection()->transaction(fn (ConnectionInterface $db) => $this->append($db, $row), 3);

        return (new AuditLog)->setConnection($this->connection()->getName())->newQuery()->findOrFail($id);
    }

    /**
     * Hash an identifier that must never be stored in plain text (e.g. the
     * email typed into a failed login), salted with the audit key.
     */
    public function hashIdentifier(string $value): string
    {
        $key = (string) (config('audit.identifier_hash_key') ?: config('app.key'));

        return hash_hmac('sha256', mb_strtolower(trim($value)), $key);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function append(ConnectionInterface $db, array $row): int
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');

        // 1. Take the write lock (portable: works where FOR UPDATE is a no-op, i.e. SQLite).
        //    Do NOT trust the affected-row count: MySQL reports 0 for an UPDATE that
        //    leaves the value unchanged (same microsecond), which is not "row missing".
        $db->table('audit_chain_heads')->where('id', self::HEAD_ID)->update(['updated_at' => $now]);

        // 2. Locking read of the current tip.
        $head = $db->table('audit_chain_heads')->where('id', self::HEAD_ID)->lockForUpdate()->first();

        if ($head === null) {
            $this->initialiseHead($db);
            $db->table('audit_chain_heads')->where('id', self::HEAD_ID)->update(['updated_at' => $now]);
            $head = $db->table('audit_chain_heads')->where('id', self::HEAD_ID)->lockForUpdate()->first();
        }

        if ($head === null) {
            throw new RuntimeException('Audit chain head row is missing.');
        }

        $row['prev_hash'] = $head->last_hash;
        $row['hash'] = AuditHasher::hash($row);

        // 3. Append and advance the head.
        $id = (int) $db->table('audit_logs')->insertGetId($row);

        $db->table('audit_chain_heads')->where('id', self::HEAD_ID)->update([
            'last_log_id' => $id,
            'last_hash' => $row['hash'],
        ]);

        return $id;
    }

    private function initialiseHead(ConnectionInterface $db): void
    {
        if ($db->table('audit_logs')->exists()) {
            // Never silently restart the chain: that would hide tampering.
            throw new RuntimeException('Audit chain head row is missing while audit_logs has rows. Run audit:verify.');
        }

        $db->table('audit_chain_heads')->insertOrIgnore([
            'id' => self::HEAD_ID,
            'last_log_id' => null,
            'last_hash' => (string) config('audit.genesis_hash'),
            'updated_at' => null,
        ]);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function entityRef(Model|array|null $entity): array
    {
        if ($entity instanceof Model) {
            $key = $entity->getKey();

            return [$entity->getMorphClass(), $key === null ? null : (string) $key];
        }

        if (is_array($entity)) {
            $type = $entity[0] ?? null;
            $id = $entity[1] ?? null;

            if (! is_string($type) || $type === '') {
                throw new InvalidAuditEntry('Entity must be a model or [type, id].');
            }

            return [$type, $id === null ? null : (string) $id];
        }

        return [null, null];
    }

    private function resolveBranch(?Request $request, mixed $user): ?int
    {
        if (self::$branchResolver !== null) {
            return $this->intOrNull((self::$branchResolver)($request, $user));
        }

        $candidates = [
            $request?->attributes->get('branch_id'),
            $request?->hasSession() ? $request->session()->get('branch_id') : null,
            $user instanceof Model ? ($user->getAttributes()['current_branch_id'] ?? null) : null,
            $user instanceof Model ? ($user->getAttributes()['branch_id'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (($branch = $this->intOrNull($candidate)) !== null) {
                return $branch;
            }
        }

        return null;
    }

    private function cleanReason(?string $reason): ?string
    {
        if ($reason === null || trim($reason) === '') {
            return null;
        }

        return mb_substr(SensitiveData::maskText(trim($reason)), 0, 500);
    }

    private function currentRequest(): ?Request
    {
        if (! $this->app->bound('request')) {
            return null;
        }

        // Scheduled/CLI runs get a synthetic request; do not record its 127.0.0.1.
        if ($this->app->runningInConsole() && ! $this->app->runningUnitTests()) {
            return null;
        }

        return $this->app->make('request');
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->connectionName ?? config('audit.connection'));
    }
}
