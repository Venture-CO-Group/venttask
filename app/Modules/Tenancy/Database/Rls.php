<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Database;

use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Row-level security for tenant tables (ADR-0002). The policy reads the request's
 * app.workspace_ids through venttask_workspace_ids(); RLS is ENABLED, not FORCED, so the
 * owner role (migrations, SECURITY DEFINER lookups) is unaffected while the app role
 * (NOBYPASSRLS, not owner) is always filtered.
 */
final class Rls
{
    public static function enable(Connection $connection, string $table, string $column = 'workspace_id'): void
    {
        foreach ([$table, $column] as $identifier) {
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $identifier) !== 1) {
                throw new InvalidArgumentException("Invalid identifier: {$identifier}");
            }
        }

        // Compare in the column's own type (ULIDs are char(26)) so the workspace_id index is usable;
        // casting the column to text would force a sequential scan on every tenant table.
        $predicate = "{$column} = ANY (venttask_workspace_ids()::bpchar[])";

        $connection->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        $connection->statement("DROP POLICY IF EXISTS {$table}_workspace_isolation ON {$table}");
        $connection->statement(
            "CREATE POLICY {$table}_workspace_isolation ON {$table} USING ({$predicate}) WITH CHECK ({$predicate})"
        );
    }
}
