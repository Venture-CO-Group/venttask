<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

/** Project roles (spec 5.2). Workspace owners and admins are project admins everywhere. */
enum ProjectRole: string
{
    case Admin = 'admin';
    case Editor = 'editor';
    case Commenter = 'commenter';
    case Viewer = 'viewer';

    /** Settings, sections, members, archive, delete. */
    public function canManage(): bool
    {
        return $this === self::Admin;
    }

    /** Create, edit, move and delete tasks. */
    public function canEditTasks(): bool
    {
        return $this === self::Admin || $this === self::Editor;
    }

    /** Comment, react (spec 5.2: commenters and up). */
    public function canComment(): bool
    {
        return $this !== self::Viewer;
    }

    public function rank(): int
    {
        return match ($this) {
            self::Admin => 4,
            self::Editor => 3,
            self::Commenter => 2,
            self::Viewer => 1,
        };
    }

    public static function strongest(?self $a, ?self $b): ?self
    {
        if ($a === null) {
            return $b;
        }

        return $b !== null && $b->rank() > $a->rank() ? $b : $a;
    }
}
