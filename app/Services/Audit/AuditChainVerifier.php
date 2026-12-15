<?php

namespace App\Services\Audit;

use Illuminate\Database\DatabaseManager;

/**
 * Walks audit_logs in id order and recomputes every hash.
 */
final class AuditChainVerifier
{
    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * @return array{ok: bool, checked: int, broken_id: int|null, problem: string|null, head_hash: string}
     */
    public function verify(?string $connection = null): array
    {
        $db = $this->db->connection($connection ?? config('audit.connection'));
        $expectedPrev = (string) config('audit.genesis_hash');
        $checked = 0;
        $lastId = null;

        foreach ($db->table('audit_logs')->orderBy('id')->lazyById(1000, 'id') as $row) {
            $checked++;

            if ((string) $row->prev_hash !== $expectedPrev) {
                return $this->fail($checked, (int) $row->id, 'prev_hash does not match the previous row (row removed, reordered or inserted out of band)', $expectedPrev);
            }

            if (! hash_equals((string) $row->hash, AuditHasher::hash($row))) {
                return $this->fail($checked, (int) $row->id, 'hash does not match row contents (row modified)', $expectedPrev);
            }

            $expectedPrev = (string) $row->hash;
            $lastId = (int) $row->id;
        }

        $head = $db->table('audit_chain_heads')->where('id', 1)->first();

        if ($head === null || (string) $head->last_hash !== $expectedPrev || ($head->last_log_id === null ? null : (int) $head->last_log_id) !== $lastId) {
            return $this->fail($checked, $head?->last_log_id === null ? null : (int) $head->last_log_id, 'chain head does not match the last row (rows removed from the end?)', $expectedPrev);
        }

        return ['ok' => true, 'checked' => $checked, 'broken_id' => null, 'problem' => null, 'head_hash' => $expectedPrev];
    }

    /**
     * @return array{ok: false, checked: int, broken_id: int|null, problem: string, head_hash: string}
     */
    private function fail(int $checked, ?int $id, string $problem, string $lastGoodHash): array
    {
        return ['ok' => false, 'checked' => $checked, 'broken_id' => $id, 'problem' => $problem, 'head_hash' => $lastGoodHash];
    }
}
