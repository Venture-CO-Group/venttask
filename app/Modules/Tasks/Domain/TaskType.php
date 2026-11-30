<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

/** spec 23.2 T2, T3: what a task is. An approval carries a decision (approval_status). */
final class TaskType
{
    public const TYPES = ['task', 'milestone', 'approval'];

    public const DECISIONS = ['approved', 'changes_requested', 'rejected'];

    /** "Convert to": the three types, or under a parent (a subtask). */
    public const CONVERSIONS = [...self::TYPES, 'subtask'];

    /** The approval_status a task of this type starts with. */
    public static function initialStatus(string $type): ?string
    {
        return $type === 'approval' ? 'pending' : null;
    }
}
