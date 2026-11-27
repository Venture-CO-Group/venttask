<?php

declare(strict_types=1);

namespace App\Modules\Search\Domain;

/**
 * The filters a search token carries (ADR-0003 in the engine's words) — the same rule as
 * TaskAccess / ProjectAccess::visibleSql:
 *  - owner / admin: every project; tasks in a project, and private tasks only their own;
 *  - member: open projects and the ones they belong to; tasks likewise; private tasks their own;
 *  - guest: only what they were added to (readers), never the open rest.
 */
final class SearchFilter
{
    /** @param  array<string, string>  $roles  workspace id => role */
    public static function tasks(string $sub, array $roles): string
    {
        return self::join($roles, fn (string $role, string $in): string => match ($role) {
            'owner', 'admin' => "({$in} AND (in_project = true OR readers = ".self::quote($sub).'))',
            'member' => "({$in} AND (open = true OR readers = ".self::quote($sub).'))',
            default => "({$in} AND readers = ".self::quote($sub).')',
        });
    }

    /** @param  array<string, string>  $roles  workspace id => role */
    public static function projects(string $sub, array $roles): string
    {
        return self::join($roles, fn (string $role, string $in): string => match ($role) {
            'owner', 'admin' => "({$in})",
            'member' => "({$in} AND (open = true OR readers = ".self::quote($sub).'))',
            default => "({$in} AND readers = ".self::quote($sub).')',
        });
    }

    /**
     * @param  array<string, string>  $roles
     * @param  callable(string, string): string  $clause
     */
    private static function join(array $roles, callable $clause): string
    {
        $byRole = [];
        foreach ($roles as $workspaceId => $role) {
            $byRole[in_array($role, ['owner', 'admin', 'member'], true) ? $role : 'guest'][] = (string) $workspaceId;
        }
        $parts = [];
        foreach ($byRole as $role => $ids) {
            $parts[] = $clause($role, 'workspace_id IN ['.implode(', ', array_map(self::quote(...), $ids)).']');
        }

        return $parts === [] ? 'workspace_id = "-"' : implode(' OR ', $parts);
    }

    private static function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }
}
