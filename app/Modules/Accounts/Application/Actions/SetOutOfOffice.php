<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Application\Queries\OutOfOffice;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Tenancy\Application\Queries\SharesWorkspace;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Out of office on / changed (M6.1): the account's own, for all its workspaces. The person who
 * covers must share a workspace with them — nobody can name a stranger (or find out one exists).
 */
final class SetOutOfOffice
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly SharesWorkspace $shares,
        private readonly OutOfOffice $query,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  array{starts_on: string, ends_on: string, message?: string|null, delegate_sub?: string|null, pause_digest?: bool, inbox_only?: bool}  $input
     * @return array<string, mixed> OutOfOffice::mine
     */
    public function handle(string $sub, array $input): array
    {
        $delegate = $input['delegate_sub'] ?? null;
        if ($delegate !== null && ($delegate === $sub || ! $this->shares->handle($sub, $delegate))) {
            throw ValidationException::withMessages(['delegate_sub' => ['validation.exists']]);
        }
        $message = isset($input['message']) ? trim($input['message']) : null;

        $this->db->transaction(function () use ($sub, $input, $delegate, $message): void {
            $existed = $this->db->table('user_out_of_office')->where('sub', $sub)->exists();
            $this->db->table('user_out_of_office')->upsert([[
                'sub' => $sub,
                'starts_on' => $input['starts_on'],
                'ends_on' => $input['ends_on'],
                'message' => $message === '' ? null : $message,
                'delegate_sub' => $delegate,
                'pause_digest' => $input['pause_digest'] ?? true,
                'inbox_only' => $input['inbox_only'] ?? true,
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['sub'], ['starts_on', 'ends_on', 'message', 'delegate_sub', 'pause_digest', 'inbox_only', 'updated_at']);
            $this->audit->record($existed ? 'out_of_office.updated' : 'out_of_office.set', null, 'user_profile', $sub, null, ['starts_on' => $input['starts_on'], 'ends_on' => $input['ends_on']], $sub);
        });

        return (array) $this->query->mine($sub);
    }

    /** Back in the office (switched off by hand). */
    public function clear(string $sub): void
    {
        $this->db->transaction(function () use ($sub): void {
            if ($this->db->table('user_out_of_office')->where('sub', $sub)->delete() > 0) {
                $this->audit->record('out_of_office.cleared', null, 'user_profile', $sub, null, null, $sub);
            }
        });
    }
}
