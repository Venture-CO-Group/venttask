<?php

declare(strict_types=1);

describe('tenant isolation (ADR-0002) — M0.3', function () {
    it('lets a member of workspace A see none of workspace B rows with raw SQL in workspace context')->todo();
    it('lets a member of A see none of B rows in the personal cross-workspace context')->todo();
    it('ignores any client-supplied workspace list (header, query, body)')->todo();
    it('runs the app role without BYPASSRLS and not as table owner')->todo();
    it('has an RLS policy on every table outside the platform allowlist')->todo();
    it('refuses to run a queued job without a WorkspaceContext')->todo();
    it('returns 404, never 403, for another workspace resource on every route')->todo();
    it('has no users table and no password column')->todo();
});
