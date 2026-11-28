-- ventTask restore-test invariants (M5.6), run by venture-infra's restore-test-pg.sh against the
-- restored nightly dump, as the superuser of a throwaway, network-less container.
-- Every row: <label>|<t or f>|<detail>. Any f fails the restore test.
-- Goes to venture-infra/boxes/products/restore-checks/venttask.sql (HUMAN-QUEUE H29).
-- tests/Feature/Platform/RestoreChecksTest.php runs this file against the test database in CI.

-- The schema came back: the migrations ran up to a known point and the core tables exist.
SELECT 'migrations recorded',
       count(*) > 0,
       count(*) || ' migrations'
FROM migrations;

SELECT 'core tables present',
       count(*) = 8,
       coalesce(string_agg(table_name, ',' ORDER BY table_name), 'none')
FROM information_schema.tables
WHERE table_schema = 'public'
  AND table_name IN ('workspaces', 'workspace_members', 'projects', 'sections', 'tasks', 'project_tasks', 'comments', 'audit_logs');

-- Rule 1: every tenant table (a workspace_id column, and workspaces itself) still has row level
-- security on and at least one policy. A restore that lost them would open every workspace to all.
SELECT 'row level security on every tenant table',
       count(*) FILTER (WHERE NOT c.relrowsecurity) = 0,
       count(*) FILTER (WHERE NOT c.relrowsecurity) || ' without RLS of ' || count(*)
           || coalesce(': ' || string_agg(c.relname, ',') FILTER (WHERE NOT c.relrowsecurity), '')
FROM pg_class c
JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
WHERE c.relkind = 'r'
  AND (c.relname = 'workspaces' OR EXISTS (
      SELECT 1 FROM information_schema.columns col
      WHERE col.table_schema = 'public' AND col.table_name = c.relname AND col.column_name = 'workspace_id'));

SELECT 'a policy on every tenant table',
       count(*) FILTER (WHERE policies = 0) = 0,
       count(*) FILTER (WHERE policies = 0) || ' without a policy'
           || coalesce(': ' || string_agg(relname, ',') FILTER (WHERE policies = 0), '')
FROM (
    SELECT c.relname, (SELECT count(*) FROM pg_policies p WHERE p.schemaname = 'public' AND p.tablename = c.relname) AS policies
    FROM pg_class c
    JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
    WHERE c.relkind = 'r'
      AND (c.relname = 'workspaces' OR EXISTS (
          SELECT 1 FROM information_schema.columns col
          WHERE col.table_schema = 'public' AND col.table_name = c.relname AND col.column_name = 'workspace_id'))
) tenant;

-- Identity lives in ventSSO: no users table and no password column ever came back.
SELECT 'no users table, no password column',
       NOT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'users')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND column_name ILIKE '%password%'),
       'identity stays in ventSSO';

-- Rule 8 / ADR-0010: a sealed Asana token never outlives its run.
SELECT 'no Asana token kept after a run',
       count(*) = 0,
       count(*) || ' finished run(s) still holding a token'
FROM import_runs
WHERE token_sealed IS NOT NULL AND status IN ('done', 'failed', 'cancelled', 'undone');

-- ADR-0005: undo tokens are stored as hashes only.
SELECT 'undo tokens stored as hashes only',
       NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'undo_tokens' AND column_name = 'token'),
       'token_hash only';

-- The data hangs together: a task placed in a project, the project and the section all belong to
-- the same workspace (a cross-workspace link would show one tenant's task inside another's project).
SELECT 'project placements stay inside one workspace',
       count(*) = 0,
       count(*) || ' placement(s) crossing workspaces'
FROM project_tasks pt
LEFT JOIN tasks t ON t.id = pt.task_id
LEFT JOIN projects p ON p.id = pt.project_id
LEFT JOIN sections s ON s.id = pt.section_id
WHERE t.id IS NULL OR p.id IS NULL
   OR t.workspace_id <> pt.workspace_id
   OR p.workspace_id <> pt.workspace_id
   OR (pt.section_id IS NOT NULL AND (s.id IS NULL OR s.project_id <> pt.project_id));

SELECT 'subtasks stay inside their parent''s workspace',
       count(*) = 0,
       count(*) || ' subtask(s) crossing workspaces or orphaned'
FROM tasks child
LEFT JOIN tasks parent ON parent.id = child.parent_id
WHERE child.parent_id IS NOT NULL AND (parent.id IS NULL OR parent.workspace_id <> child.workspace_id);

SELECT 'comments stay with their task''s workspace',
       count(*) = 0,
       count(*) || ' comment(s) crossing workspaces or orphaned'
FROM comments c
LEFT JOIN tasks t ON t.id = c.task_id
WHERE t.id IS NULL OR t.workspace_id <> c.workspace_id;

-- Manual order survives: every placement and task has a position key.
SELECT 'positions present',
       (SELECT count(*) FROM project_tasks WHERE position IS NULL OR position = '') = 0
           AND (SELECT count(*) FROM tasks WHERE position IS NULL OR position = '') = 0,
       'fractional position keys (ADR-0004)';

-- Every workspace still has an owner (a workspace without one cannot be managed or deleted).
SELECT 'every workspace has an owner',
       count(*) = 0,
       count(*) || ' workspace(s) without an owner'
FROM workspaces w
WHERE NOT EXISTS (SELECT 1 FROM workspace_members m WHERE m.workspace_id = w.id AND m.role = 'owner');
