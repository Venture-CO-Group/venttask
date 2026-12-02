<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Actions;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Realtime\Application\Queries\CrdtSubjects;
use App\Modules\Realtime\Domain\CrdtRefused;
use App\Modules\Realtime\Infrastructure\CrdtSignal;
use App\Modules\Tasks\Domain\Contracts\CrdtDescriptions;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * M7.10 (ADR-0024): the CRDT log of one subject — append, pull, snapshot, checkpoint. The server
 * never reads a Yjs update: it checks the subject's rights (404 before anything else, then 403),
 * bounds sizes and rates, hands out a monotonic seq under the subject's row lock, and keeps the
 * epoch. The epoch is built on a fingerprint of the canonical JSON: when the description changed
 * any other way, the next request starts a new epoch (crdt.reset) and the old one's writes are
 * refused. A signal goes out only after the commit, with ids and numbers only.
 */
final class CrdtLog
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CrdtSubjects $subjects,
        private readonly CrdtDescriptions $descriptions,
    ) {}

    /** @return array<string, mixed> everything a client needs to (re)start: the log of the epoch and the canonical text */
    public function state(WorkspaceContext $context, string $type, string $id): array
    {
        $access = $this->read($context, $type, $id);
        [$subject, $reset] = $this->current($context, $type, $id);
        $this->afterReset($context, $type, $id, $subject, $reset);
        $log = $this->log($type, $id, $subject, 0);
        $canonical = $type === 'task_description' ? $this->descriptions->canonical($id) : null;

        return [
            'subject' => $type, 'id' => $id, 'can_edit' => $access['write'], ...$log,
            'snapshot_due' => $this->snapshotDue($subject),
            'canonical' => $canonical,
        ];
    }

    /** @return array<string, mixed> what came after $after in this epoch (with the snapshot when the puller is behind it) */
    public function pull(WorkspaceContext $context, string $type, string $id, mixed $epoch, mixed $after): array
    {
        $this->read($context, $type, $id);
        [$epoch, $after] = [self::int($epoch, 'epoch', 1), self::int($after, 'after', 0)];
        [$subject, $reset] = $this->current($context, $type, $id);
        $this->afterReset($context, $type, $id, $subject, $reset);
        if ((int) $subject->epoch !== $epoch) {
            throw CrdtRefused::epochChanged((int) $subject->epoch);
        }

        return $this->log($type, $id, $subject, $after);
    }

    /**
     * @param  array<string, mixed>  $input  epoch, client_update_id, update (base64)
     * @return array{seq: int, epoch: int, snapshot_due: bool, created: bool}
     */
    public function append(WorkspaceContext $context, string $type, string $id, array $input): array
    {
        $this->write($context, $type, $id);
        $epoch = self::int($input['epoch'] ?? null, 'epoch', 1);
        $clientId = $input['client_update_id'] ?? null;
        if (! is_string($clientId) || ! Str::isUuid($clientId)) {
            throw ValidationException::withMessages(['client_update_id' => 'validation.uuid']);
        }
        $bytes = self::bytes($input['update'] ?? null, 'update');
        // The seed (if_empty) is the whole canonical text in one update: it may be as large as a snapshot.
        $ifEmpty = ($input['if_empty'] ?? false) === true;
        $max = (int) ($ifEmpty ? config('venttask.crdt.max_snapshot_bytes', 1048576) : config('venttask.crdt.max_update_bytes', 65536));
        if (strlen($bytes) > $max) {
            throw CrdtRefused::updateTooLarge($max);
        }
        $this->throttle('update', $context->sub, (int) config('venttask.crdt.updates_per_minute', 600));
        $this->throttleBytes($context->sub, strlen($bytes));
        // The first update of an epoch (the seed from the canonical text) only goes in while the
        // epoch is empty: two editors opening it at once — one seed wins, the other reloads.

        [$result, $subject, $reset] = $this->db->transaction(function () use ($context, $type, $id, $epoch, $clientId, $bytes, $ifEmpty): array {
            [$subject, $reset] = $this->open($context, $type, $id);
            // The same update again (a retry after a lost answer): its seq, nothing new.
            $seen = $this->db->table('crdt_updates')->where('subject_type', $type)->where('subject_id', $id)->where('client_update_id', $clientId)->first(['seq', 'epoch']);
            if ($seen !== null) {
                // Kept in an epoch that is over: the client must start again like any other writer of it.
                if ((int) $seen->epoch !== (int) $subject->epoch) {
                    return [null, $subject, $reset];
                }

                return [['seq' => (int) $seen->seq, 'epoch' => (int) $seen->epoch, 'snapshot_due' => $this->snapshotDue($subject), 'created' => false], $subject, $reset];
            }
            if ((int) $subject->epoch !== $epoch) {
                return [null, $subject, $reset];
            }
            if ($ifEmpty && $this->db->table('crdt_updates')->where('subject_type', $type)->where('subject_id', $id)->where('epoch', $epoch)->exists()) {
                return [CrdtRefused::notEmpty(), $subject, $reset];
            }
            // Past the byte budget since the last snapshot: the log starts again from the canonical text.
            $budget = (int) config('venttask.crdt.max_bytes_since_snapshot', 16_777_216);
            if ((int) $subject->bytes_since_snapshot + strlen($bytes) > $budget) {
                $this->bump($subject, $this->fingerprint($type, $id));

                return [null, $subject, true];
            }
            $seq = (int) $subject->last_seq + 1;
            $this->db->insert(
                'insert into crdt_updates (id, workspace_id, subject_type, subject_id, epoch, seq, "update", client_update_id, author_sub, created_at) values (?, ?, ?, ?, ?, ?, decode(?, \'base64\'), ?, ?, now())',
                [(string) Str::ulid(), $context->workspaceId, $type, $id, $epoch, $seq, base64_encode($bytes), $clientId, $context->sub],
            );
            $this->db->table('crdt_subjects')->where('id', $subject->id)->update([
                'last_seq' => $seq, 'updates_since_snapshot' => (int) $subject->updates_since_snapshot + 1,
                'bytes_since_snapshot' => (int) $subject->bytes_since_snapshot + strlen($bytes), 'updated_at' => now(),
            ]);
            $subject->last_seq = $seq;
            $subject->updates_since_snapshot = (int) $subject->updates_since_snapshot + 1;

            return [['seq' => $seq, 'epoch' => $epoch, 'snapshot_due' => $this->snapshotDue($subject), 'created' => true], $subject, $reset];
        });
        $this->afterReset($context, $type, $id, $subject, $reset);
        if ($result instanceof CrdtRefused) {
            throw $result;
        }
        if ($result === null) {
            throw CrdtRefused::epochChanged((int) $subject->epoch);
        }
        if ($result['created']) {
            $this->signal(new CrdtSignal('crdt', (string) $context->workspaceId, $type, $id, $result['seq'], $result['epoch']));
        }

        return $result;
    }

    /** @param  array<string, mixed>  $input  epoch, upto_seq, state (base64) */
    public function snapshot(WorkspaceContext $context, string $type, string $id, array $input): int
    {
        $this->write($context, $type, $id);
        $epoch = self::int($input['epoch'] ?? null, 'epoch', 1);
        $upto = self::int($input['upto_seq'] ?? null, 'upto_seq', 1);
        $bytes = self::bytes($input['state'] ?? null, 'state');
        $max = (int) config('venttask.crdt.max_snapshot_bytes', 1048576);
        if (strlen($bytes) > $max) {
            throw CrdtRefused::snapshotTooLarge($max);
        }
        $this->throttle('snapshot', $context->sub, (int) config('venttask.crdt.snapshots_per_minute', 6));

        [$refusal, $subject, $reset] = $this->db->transaction(function () use ($context, $type, $id, $epoch, $upto, $bytes): array {
            [$subject, $reset] = $this->open($context, $type, $id);
            if ((int) $subject->epoch !== $epoch) {
                return [CrdtRefused::epochChanged((int) $subject->epoch), $subject, $reset];
            }
            if ($upto > (int) $subject->last_seq) {
                return [CrdtRefused::unknownSeq($upto), $subject, $reset];
            }
            if ($upto <= (int) $subject->snapshot_seq) {
                return [null, $subject, $reset]; // an older or the same compaction: nothing to keep
            }
            // Only when the server asked for one (snapshot_due): a snapshot is unvalidated state that
            // late joiners load, so nobody uploads one at will.
            if (! $this->snapshotDue($subject)) {
                return [CrdtRefused::snapshotNotDue(), $subject, $reset];
            }
            $this->db->insert(
                'insert into crdt_snapshots (id, workspace_id, subject_type, subject_id, epoch, upto_seq, state, author_sub, created_at) values (?, ?, ?, ?, ?, ?, decode(?, \'base64\'), ?, now())',
                [(string) Str::ulid(), $context->workspaceId, $type, $id, $epoch, $upto, base64_encode($bytes), $context->sub],
            );
            // Only the latest snapshot is kept: an earlier one is superseded at once (B2).
            $this->db->table('crdt_snapshots')->where('subject_type', $type)->where('subject_id', $id)->where('upto_seq', '<', $upto)->delete();
            $since = $this->db->selectOne(
                'select count(*) as n, coalesce(sum(octet_length("update")), 0) as b from crdt_updates where subject_type = ? and subject_id = ? and epoch = ? and seq > ?',
                [$type, $id, $epoch, $upto],
            );
            $this->db->table('crdt_subjects')->where('id', $subject->id)->update([
                'snapshot_seq' => $upto, 'updates_since_snapshot' => (int) $since->n, 'bytes_since_snapshot' => (int) $since->b, 'updated_at' => now(),
            ]);

            return [null, $subject, $reset];
        });
        $this->afterReset($context, $type, $id, $subject, $reset);
        if ($refusal !== null) {
            throw $refusal;
        }

        return $upto;
    }

    /**
     * The client's debounced checkpoint (5 s idle, blur, at the latest 30 s): its Tiptap JSON at
     * $seq becomes the canonical description — validated against the allowlist (422), never from
     * an older seq, a seq not handed out yet, or another epoch.
     *
     * @param  array<string, mixed>  $input  epoch, seq, description
     * @return array{version: int, description_version: int, checkpoint_seq: int}
     */
    public function checkpoint(WorkspaceContext $context, string $type, string $id, array $input): array
    {
        $this->write($context, $type, $id);
        if ($type !== 'task_description') {
            throw CrdtRefused::unsupported(); // a doc keeps If-Match saving in M7 (ADR-0024)
        }
        $epoch = self::int($input['epoch'] ?? null, 'epoch', 1);
        $seq = self::int($input['seq'] ?? null, 'seq', 0);
        $document = $input['description'] ?? null;
        if (! is_array($document)) {
            throw ValidationException::withMessages(['description' => 'errors.rich_text_invalid']);
        }
        $this->throttle('checkpoint', $context->sub, (int) config('venttask.crdt.checkpoints_per_minute', 30));

        [$outcome, $subject, $reset] = $this->db->transaction(function () use ($context, $type, $id, $epoch, $seq, $document): array {
            [$subject, $reset] = $this->open($context, $type, $id);
            if ((int) $subject->epoch !== $epoch) {
                return [CrdtRefused::epochChanged((int) $subject->epoch), $subject, $reset];
            }
            if ($seq > (int) $subject->last_seq) {
                return [CrdtRefused::unknownSeq($seq), $subject, $reset];
            }
            if ($seq < (int) $subject->checkpoint_seq) {
                return [CrdtRefused::staleCheckpoint((int) $subject->checkpoint_seq), $subject, $reset];
            }
            // One activity line per person per sitting: later checkpoints of the same person fold into it.
            $fold = (int) config('venttask.crdt.activity_fold_minutes', 15);
            $activity = $subject->checkpoint_by !== $context->sub || $subject->checkpoint_at === null
                || strtotime((string) $subject->checkpoint_at) < now()->subMinutes($fold)->getTimestamp();
            try {
                $written = $this->descriptions->checkpoint($context, $id, $document, (string) $subject->canonical_hash, $activity);
            } catch (InvalidRichText $e) {
                return [$e->toValidation('description'), $subject, $reset];
            }
            if ($written === null) {
                // The description changed another way since this epoch began: a new epoch, this one is over.
                $this->bump($subject, (string) $this->descriptions->fingerprint($id));

                return [CrdtRefused::epochChanged((int) $subject->epoch), $subject, true];
            }
            $this->db->table('crdt_subjects')->where('id', $subject->id)->update([
                'canonical_hash' => $written['fingerprint'], 'checkpoint_seq' => $seq, 'updated_at' => now(),
                // Who saved last (for folding activity lines) moves only when the text did.
                ...($written['written'] ? ['checkpoint_at' => now(), 'checkpoint_by' => $context->sub] : []),
            ]);

            return [['version' => $written['version'], 'description_version' => $written['description_version'], 'checkpoint_seq' => $seq], $subject, $reset];
        });
        $this->afterReset($context, $type, $id, $subject, $reset);
        if ($outcome instanceof Throwable) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * An editor's client could not load the shared state (a broken update or snapshot — the
     * server never reads them): start a new epoch from the canonical JSON for everyone (ADR-0024).
     * Only for the epoch the client is in — a later one already restarted. Rate-limited.
     *
     * @param  array<string, mixed>  $input  epoch
     */
    public function restart(WorkspaceContext $context, string $type, string $id, array $input): int
    {
        $this->write($context, $type, $id);
        $epoch = self::int($input['epoch'] ?? null, 'epoch', 1);
        $this->throttle('reset', $context->sub, (int) config('venttask.crdt.resets_per_minute', 3));
        [$subject, $reset] = $this->db->transaction(function () use ($context, $type, $id, $epoch): array {
            [$subject, $reset] = $this->open($context, $type, $id);
            if (! $reset && (int) $subject->epoch === $epoch) {
                $this->bump($subject, $this->fingerprint($type, $id));
                $reset = true;
            }

            return [$subject, $reset];
        });
        if ($reset) {
            Log::info('crdt_restart_requested', ['event' => 'crdt_restart_requested', 'workspace_id' => $context->workspaceId, 'subject' => $type, 'subject_id' => $id, 'actor' => $context->sub]);
        }
        $this->afterReset($context, $type, $id, $subject, $reset);

        return (int) $subject->epoch;
    }

    /**
     * After any committed change of the subject (TaskChanged): if its description is no longer
     * what the epoch was built on, start a new epoch and tell the listeners (crdt.reset).
     */
    public function reconcile(WorkspaceContext $context, string $type, string $id): void
    {
        $exists = $this->db->table('crdt_subjects')->where('subject_type', $type)->where('subject_id', $id)->exists();
        if (! $exists) {
            return; // nobody edits it together: nothing to reset
        }
        [$subject, $reset] = $this->db->transaction(fn (): array => $this->open($context, $type, $id));
        $this->afterReset($context, $type, $id, $subject, $reset);
    }

    /**
     * Retention (PruneCrdt, inside the workspace's scope): a new epoch from the canonical text when
     * the text changed another way, or when the epoch began before $cutoff and nobody wrote since
     * $idleSince — so the old log becomes a dead epoch and goes.
     *
     * @return bool whether a new epoch began
     */
    public function expire(WorkspaceContext $context, string $type, string $id, \DateTimeInterface $cutoff, \DateTimeInterface $idleSince): bool
    {
        [$subject, $reset] = $this->db->transaction(function () use ($context, $type, $id, $cutoff, $idleSince): array {
            [$subject, $reset] = $this->open($context, $type, $id);
            if ($reset) {
                return [$subject, true];
            }
            $ages = $this->db->selectOne(
                'select least(min(u.first), min(n.first)) as first, greatest(max(u.last), max(n.last)) as last
                 from (select min(created_at) as first, max(created_at) as last from crdt_updates where subject_type = ? and subject_id = ? and epoch = ?) u,
                      (select min(created_at) as first, max(created_at) as last from crdt_snapshots where subject_type = ? and subject_id = ? and epoch = ?) n',
                [$type, $id, (int) $subject->epoch, $type, $id, (int) $subject->epoch],
            );
            if ($ages?->first !== null && strtotime((string) $ages->first) < $cutoff->getTimestamp() && strtotime((string) $ages->last) < $idleSince->getTimestamp()) {
                $this->bump($subject, $this->fingerprint($type, $id));

                return [$subject, true];
            }

            return [$subject, false];
        });
        $this->afterReset($context, $type, $id, $subject, $reset);

        return $reset;
    }

    /**
     * For readers: the row without a lock while it is in step with the canonical text; only a
     * missing row or a changed text takes the locked path (create / new epoch).
     *
     * @return array{0: object, 1: bool}
     */
    private function current(WorkspaceContext $context, string $type, string $id): array
    {
        $subject = $this->db->table('crdt_subjects')->where('subject_type', $type)->where('subject_id', $id)->first();
        if ($subject !== null && $subject->canonical_hash === $this->fingerprint($type, $id)) {
            return [$subject, false];
        }

        return $this->db->transaction(fn (): array => $this->open($context, $type, $id));
    }

    /**
     * The subject's row, created on first use and locked; a new epoch when the canonical text
     * changed another way since the epoch began.
     *
     * @return array{0: object, 1: bool} the row and whether this call started a new epoch
     */
    private function open(WorkspaceContext $context, string $type, string $id): array
    {
        $this->db->insert(
            'insert into crdt_subjects (id, workspace_id, subject_type, subject_id, canonical_hash, created_at, updated_at) values (?, ?, ?, ?, ?, now(), now()) on conflict (workspace_id, subject_type, subject_id) do nothing',
            [(string) Str::ulid(), $context->workspaceId, $type, $id, $this->fingerprint($type, $id)],
        );
        $subject = $this->db->table('crdt_subjects')->where('subject_type', $type)->where('subject_id', $id)->lockForUpdate()->first()
            ?? throw new ResourceNotFound;
        $current = $this->fingerprint($type, $id);
        if ($subject->canonical_hash !== $current) {
            $this->bump($subject, $current);

            return [$subject, true];
        }

        return [$subject, false];
    }

    private function bump(object $subject, ?string $fingerprint): void
    {
        $subject->epoch = (int) $subject->epoch + 1;
        $subject->canonical_hash = $fingerprint;
        $subject->snapshot_seq = 0;
        $subject->updates_since_snapshot = 0;
        $subject->bytes_since_snapshot = 0;
        $subject->checkpoint_seq = (int) $subject->last_seq;
        $this->db->table('crdt_subjects')->where('id', $subject->id)->update([
            'epoch' => $subject->epoch, 'canonical_hash' => $fingerprint, 'snapshot_seq' => 0, 'updates_since_snapshot' => 0, 'bytes_since_snapshot' => 0,
            'checkpoint_seq' => $subject->checkpoint_seq, 'updated_at' => now(),
        ]);
        // The old epoch is over for good: its log goes now, not at night (security re-review S1) —
        // so restarting epochs cannot pile up storage between two prunes.
        foreach (['crdt_updates', 'crdt_snapshots'] as $table) {
            $this->db->table($table)->where('subject_type', $subject->subject_type)->where('subject_id', $subject->subject_id)->where('epoch', '<', $subject->epoch)->delete();
        }
    }

    /** The doc subject is not wired to its canonical text yet: no fingerprint, no reset (ADR-0024). */
    private function fingerprint(string $type, string $id): ?string
    {
        return $type === 'task_description' ? $this->descriptions->fingerprint($id) : '';
    }

    /**
     * @return array{epoch: int, seq: int, snapshot: array{upto_seq: int, state: string}|null, updates: list<array{seq: int, update: string}>, more: bool}
     */
    private function log(string $type, string $id, object $subject, int $after): array
    {
        $epoch = (int) $subject->epoch;
        $snapshot = null;
        if ($after < (int) $subject->snapshot_seq) {
            // The newest snapshot at or past the one the (lock-free) row named: a newer one may have
            // replaced it in between. None at all: the epoch moved on — the client reloads.
            $row = $this->db->selectOne(
                'select upto_seq, encode(state, \'base64\') as state from crdt_snapshots where subject_type = ? and subject_id = ? and epoch = ? and upto_seq >= ? order by upto_seq desc limit 1',
                [$type, $id, $epoch, (int) $subject->snapshot_seq],
            );
            if ($row === null) {
                throw CrdtRefused::epochChanged($epoch + 1);
            }
            $snapshot = ['upto_seq' => (int) $row->upto_seq, 'state' => str_replace("\n", '', (string) $row->state)];
            $after = (int) $row->upto_seq;
        }
        // At most pull_limit updates and pull_bytes (the first one always): the rest on the next pull.
        $limit = max(1, (int) config('venttask.crdt.pull_limit', 500));
        $budget = max(1, (int) config('venttask.crdt.pull_bytes', 2_097_152));
        $sizes = $this->db->select(
            'select seq, octet_length("update") as size from crdt_updates where subject_type = ? and subject_id = ? and epoch = ? and seq > ? order by seq limit ?',
            [$type, $id, $epoch, $after, $limit + 1],
        );
        $take = 0;
        $total = 0;
        foreach ($sizes as $row) {
            if ($take >= $limit || ($take > 0 && $total + (int) $row->size > $budget)) {
                break;
            }
            $total += (int) $row->size;
            $take++;
        }
        $more = $take < count($sizes);
        $rows = $take === 0 ? [] : $this->db->select(
            'select seq, encode("update", \'base64\') as "update" from crdt_updates where subject_type = ? and subject_id = ? and epoch = ? and seq > ? and seq <= ? order by seq',
            [$type, $id, $epoch, $after, (int) $sizes[$take - 1]->seq],
        );
        $updates = array_map(fn (object $r): array => ['seq' => (int) $r->seq, 'update' => str_replace("\n", '', (string) $r->update)], $rows);

        return ['epoch' => $epoch, 'seq' => (int) $subject->last_seq, 'snapshot' => $snapshot, 'updates' => $updates, 'more' => $more];
    }

    private function snapshotDue(object $subject): bool
    {
        return (int) $subject->updates_since_snapshot >= max(1, (int) config('venttask.crdt.snapshot_every', 500));
    }

    /** @return array{read: bool, write: bool} */
    private function read(WorkspaceContext $context, string $type, string $id): array
    {
        if (! CrdtSubjects::enabled($type)) {
            throw new ResourceNotFound;
        }

        return $this->subjects->access($context, $type, $id) ?? throw new ResourceNotFound;
    }

    private function write(WorkspaceContext $context, string $type, string $id): void
    {
        if (! $this->read($context, $type, $id)['write']) {
            throw new Forbidden;
        }
    }

    private function throttle(string $kind, string $sub, int $perMinute): void
    {
        $scale = app()->environment('local') ? max(1, (int) config('venttask.throttle_multiplier', 1)) : 1;
        $key = "crdt:{$kind}:{$sub}";
        if (RateLimiter::tooManyAttempts($key, max(1, $perMinute * $scale))) {
            throw CrdtRefused::rateLimited(RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);
    }

    /** Bytes per member per minute (B2): request counts alone would let 64 KB updates pile up. */
    private function throttleBytes(string $sub, int $bytes): void
    {
        $scale = app()->environment('local') ? max(1, (int) config('venttask.throttle_multiplier', 1)) : 1;
        $max = max(1, (int) config('venttask.crdt.bytes_per_minute', 4_194_304) * $scale);
        $key = "crdt:bytes:{$sub}";
        if (RateLimiter::attempts($key) + $bytes > $max) {
            throw CrdtRefused::rateLimited(RateLimiter::availableIn($key));
        }
        RateLimiter::increment($key, 60, $bytes);
    }

    private function afterReset(WorkspaceContext $context, string $type, string $id, object $subject, bool $reset): void
    {
        if ($reset) {
            Log::info('crdt_epoch_reset', ['event' => 'crdt_epoch_reset', 'workspace_id' => $context->workspaceId, 'subject' => $type, 'subject_id' => $id, 'epoch' => (int) $subject->epoch]);
            // To everyone, the tab that caused it too (it may hold an editor of the old epoch).
            $this->signal(new CrdtSignal('crdt.reset', (string) $context->workspaceId, $type, $id, (int) $subject->last_seq, (int) $subject->epoch), false);
        }
    }

    /** Best effort, after the commit: a lost signal costs a moment, the next pull or reconnect catches up. */
    private function signal(CrdtSignal $signal, bool $toOthers = true): void
    {
        try {
            $pending = broadcast($signal);
            if ($toOthers) {
                $pending->toOthers();
            }
        } catch (Throwable $e) {
            Log::warning('crdt_signal_failed', ['event' => 'crdt_signal_failed', 'exception' => $e::class]);
        }
    }

    private static function int(mixed $value, string $field, int $min): int
    {
        if (is_int($value) || (is_string($value) && preg_match('/^\d{1,18}$/', $value) === 1)) {
            $int = (int) $value;
            if ($int >= $min) {
                return $int;
            }
        }
        throw ValidationException::withMessages([$field => 'validation.integer']);
    }

    private static function bytes(mixed $value, string $field): string
    {
        $bytes = is_string($value) && $value !== '' ? base64_decode($value, true) : false;
        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages([$field => 'validation.string']);
        }

        return $bytes;
    }
}
