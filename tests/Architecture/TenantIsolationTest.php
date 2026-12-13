<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Collaboration\Application\Actions\Comments;
use App\Modules\Collaboration\Application\Actions\ProjectDocs;
use App\Modules\Collaboration\Application\Actions\ProjectPosts;
use App\Modules\Files\Application\Actions\Attachments;
use App\Modules\Notifications\Application\Actions\InboxMarks;
use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Projects\Application\Actions\CreateProject;
use App\Modules\Projects\Application\Actions\ManageFolders;
use App\Modules\Projects\Application\Actions\SavedViews;
use App\Modules\Projects\Application\Actions\SaveSidebar;
use App\Modules\Projects\Application\Actions\SaveTemplate;
use App\Modules\Projects\Application\Actions\SaveViewPreferences;
use App\Modules\Projects\Application\Actions\StatusUpdates;
use App\Modules\Search\Application\Actions\RecordRecentItem;
use App\Modules\Tasks\Application\Actions\ManageForms;
use App\Modules\Tasks\Application\Actions\ManagePublicBoardLinks;
use App\Modules\Tasks\Application\Actions\PlanMyDay;
use App\Modules\Tasks\Application\Actions\SetMemberCapacity;
use App\Modules\Tasks\Application\Actions\TrackTime;
use App\Modules\Tasks\Application\Actions\UpdateTask;
use App\Modules\Tenancy\Application\Queries\WorkspaceContextResolver;
use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceAware;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\MissingWorkspaceContext;
use App\Modules\Tenancy\Domain\Queue\WithWorkspaceContext;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use App\Modules\Tenancy\Http\Middleware\ScopeToMyWorkspaces;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspace;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspaceInPhases;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\Api;
use Tests\Support\Tenancy;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

/** Tables that hold no tenant data and therefore carry no RLS policy. */
const PLATFORM_TABLES = [
    'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'user_profiles',
    // M0.6 primitives: keyed by account or by event, never by workspace (payloads stay server-side).
    'idempotency_keys', 'outbox', 'processed_events',
    // M2.3: an account's own notification settings (keyed by sub; read and written only as that sub).
    'notification_preferences', 'digest_runs',
    // M5.7: venture-co-group/security-events' outbox — VSES events (ids only) waiting for ventSec.
    'security_event_outbox',
    // spec 18: erasures ventSSO asked for, until the owner-role command carries them out (keyed by sub).
    'account_erasures',
    // ventSSO v1.11: which organisation members are ventTask guests (keyed by org and sub, no workspace data).
    'account_org_guests',
    // M6.1: an account's own out-of-office (keyed by sub, the same in every workspace).
    'user_out_of_office',
    // M6.7 E5: an account's own browser push subscriptions (keyed by sub, one per device, every workspace).
    'push_subscriptions',
    // M6.8 I1 / I2: an account's own calendar feed and e-mail-to-task address (keyed by sub, every
    // workspace; the secret only as a hash + sealed copy). The address's target workspace is a checked
    // preference (target_workspace_id), never a scope: each e-mail re-resolves the membership.
    'calendar_feeds', 'inbound_addresses',
    // M6.8 G1: a person's own Google grant (sub + provider; the refresh token only sealed). It is used
    // in every workspace they belong to and checked against each one's switch and allowed domains on
    // every use — the person's, not a workspace's (its drive_links are tenant data, with RLS).
    'oauth_connections',
];

/** @return list<string> every public table that carries a workspace_id column, plus workspaces itself */
function tenantTables(): array
{
    $tables = DB::select(
        "select table_name from information_schema.columns
         where table_schema = 'public' and column_name = 'workspace_id' and table_name not like 'zz_probe_%'
         order by table_name"
    );

    return array_merge(['workspaces'], array_map(fn ($t) => $t->table_name, $tables));
}

/** Counts rows of workspace $foreign visible through raw SQL inside the given context. */
function foreignRowsVisible(WorkspaceContext $context, string $foreign): array
{
    return app(WorkspaceScope::class)->run($context, function () use ($foreign): array {
        $visible = [];

        foreach (tenantTables() as $table) {
            $column = $table === 'workspaces' ? 'id' : 'workspace_id';
            $count = DB::selectOne("select count(*) as c from {$table} where {$column} = ?", [$foreign])->c;
            $total = DB::selectOne("select count(*) as c from {$table}")->c;
            $visible[$table] = ['foreign' => (int) $count, 'total' => (int) $total];
        }

        return $visible;
    });
}

beforeEach(function () {
    $this->u = Tenancy::sub();
    $this->other = Tenancy::sub();
    Tenancy::profile($this->u);
    Tenancy::profile($this->other);

    $this->a = Tenancy::workspace('Alpha', [$this->u => 'member', $this->other => 'owner']);
    $this->b = Tenancy::workspace('Bravo', [$this->other => 'owner']);

    // Workspace-B fixtures for the tenant tables that the mirror does not fill.
    app(WorkspaceScope::class)->run(WorkspaceContext::scoped($this->other, $this->b['id'], 'owner'), function (): void {
        app(UndoTokens::class)->issue(IsolationProbeUndo::class, ['probe' => true]);
        // projects, project_members, sections, tasks, project_tasks (a template writes them all).
        $project = app(CreateProject::class)->handle(app(WorkspaceContext::class), ['name' => 'Bravo board', 'template' => 'kanban'], 'en');
        app(SaveViewPreferences::class)->handle(app(WorkspaceContext::class), $project->id, ['group' => 'section']);
        // M7.3: a shared saved view.
        app(SavedViews::class)->create(app(WorkspaceContext::class), $project->id, ['name' => 'Bravo view', 'view_type' => 'board', 'config' => ['group' => 'priority'], 'shared' => true]);
        $task = DB::table('tasks')->where('workspace_id', $this->b['id'])->value('id');
        app(PlanMyDay::class)->plan(app(WorkspaceContext::class), (string) $task);
        // M7.2a: task_assignees (the one write path).
        app(UpdateTask::class)->handle(app(WorkspaceContext::class), (string) $task, (int) DB::table('tasks')->where('id', $task)->value('version'), ['assignees' => [$this->other]]);
        // comments, mentions, comment_reactions (activities: written by the template's task writes).
        $comment = app(Comments::class)->post(app(WorkspaceContext::class), (string) $task, [
            'type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => ['id' => $this->other, 'label' => 'Other']]]]],
        ]);
        app(Comments::class)->react(app(WorkspaceContext::class), $comment, '👍', true);
        app(Attachments::class)->start(app(WorkspaceContext::class), (string) $task, ['name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 10]); // files
        // notifications, notification_deliveries, notification_mutes (task_followers: the task writes).
        $notification = (string) Str::ulid();
        DB::table('notifications')->insert(['id' => $notification, 'workspace_id' => $this->b['id'], 'sub' => $this->other, 'kind' => 'assigned', 'task_id' => $task, 'dedupe_key' => 'probe:'.$notification, 'created_at' => now()]);
        DB::table('notification_deliveries')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'notification_id' => $notification, 'sub' => $this->other, 'channel' => 'email', 'dedupe_key' => 'probe:mail:'.$notification, 'available_at' => now(), 'created_at' => now()]);
        app(InboxMarks::class)->mute(app(WorkspaceContext::class), $project->id, true);
        // M3.5: recurrences and dependencies.
        DB::table('task_recurrences')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'task_id' => $task, 'occurrence_on' => '2026-11-25', 'dedupe_key' => 'probe:'.Str::random(8), 'created_at' => now()]);
        DB::table('task_dependencies')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'task_id' => $task, 'blocker_id' => $task, 'created_by' => $this->other, 'created_at' => now()]);
        // M3.4: labels, custom fields and their values.
        $label = (string) Str::ulid();
        $field = (string) Str::ulid();
        $option = (string) Str::ulid();
        DB::table('labels')->insert(['id' => $label, 'workspace_id' => $this->b['id'], 'name' => 'Probe', 'color' => 'task', 'created_by' => $this->other, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('task_labels')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'task_id' => $task, 'label_id' => $label, 'created_at' => now()]);
        DB::table('custom_fields')->insert(['id' => $field, 'workspace_id' => $this->b['id'], 'project_id' => $project->id, 'name' => 'Probe', 'type' => 'select', 'position' => 'a0', 'created_by' => $this->other, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('custom_field_options')->insert(['id' => $option, 'workspace_id' => $this->b['id'], 'field_id' => $field, 'name' => 'A', 'color' => 'task', 'position' => 'a0', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('task_field_values')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'task_id' => $task, 'field_id' => $field, 'option_id' => $option, 'created_at' => now(), 'updated_at' => now()]);
        // M3.1: invitations and the invite link.
        DB::table('invitations')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'email' => 'probe@example.test', 'role' => 'member', 'invited_by' => $this->other, 'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now()]);
        $run = (string) Str::ulid();
        DB::table('import_runs')->insert(['id' => $run, 'workspace_id' => $this->b['id'], 'created_by' => $this->other, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('import_sources')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'run_id' => $run, 'position' => 0, 'file_name' => 'probe.csv', 'file_key' => 'probe', 'file_bytes' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('external_refs')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'source' => 'asana', 'entity_type' => 'task', 'external_id' => 'probe', 'entity_id' => $task, 'run_id' => $run, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('export_runs')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'created_by' => $this->other, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('import_pending_assignees')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'run_id' => $run, 'email' => 'probe@example.test', 'task_id' => $task, 'created_at' => now()]);
        DB::table('import_items')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'run_id' => $run, 'entity_type' => 'task', 'entity_id' => $task, 'action' => 'created', 'created_at' => now()]);
        DB::table('invite_links')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'token_hash' => hash('sha256', 'probe'.Str::random(8)), 'token_encrypted' => 'x', 'created_by' => $this->other, 'created_at' => now()]);
        // M6.1: folders, favourites, a person's sidebar order, recently opened.
        $folder = app(ManageFolders::class)->create(app(WorkspaceContext::class), 'Probe folder');
        DB::table('projects')->where('id', $project->id)->update(['folder_id' => $folder->id]);
        app(SaveSidebar::class)->favorite(app(WorkspaceContext::class), $project->id);
        app(SaveSidebar::class)->preferences(app(WorkspaceContext::class), ['collapsed' => [$folder->id]]);
        app(RecordRecentItem::class)->handle(app(WorkspaceContext::class), 'project', $project->id);
        // M6.2: a personal reminder.
        DB::table('task_reminders')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'task_id' => $task, 'sub' => $this->other, 'remind_at' => now()->addDay(), 'state' => 'pending', 'auto' => false, 'created_at' => now(), 'updated_at' => now()]);
        // M6.3: a status update.
        app(StatusUpdates::class)->post(app(WorkspaceContext::class), $project->id, 'on_track', ['type' => 'doc', 'content' => [['type' => 'paragraph']]]);
        // M6.3 N8: a person's capacity.
        app(SetMemberCapacity::class)->handle(app(WorkspaceContext::class), $this->other, 30);
        // M6.4 T5: a manual time entry and a running timer.
        app(TrackTime::class)->log(app(WorkspaceContext::class), (string) $task, ['minutes' => 30, 'note' => 'Probe']);
        app(TrackTime::class)->start(app(WorkspaceContext::class), (string) $task);
        app(UpdateTask::class)->handle(app(WorkspaceContext::class), (string) $task, (int) DB::table('tasks')->where('id', $task)->value('version'), ['title' => 'Renamed']);
        // M6.5 T6: a workspace template and a personal one.
        app(SaveTemplate::class)->project(app(WorkspaceContext::class), $project->id, ['name' => 'Bravo template', 'scope' => 'workspace']);
        app(SaveTemplate::class)->task(app(WorkspaceContext::class), (string) $task, ['name' => 'Bravo task', 'scope' => 'personal']);
        // M6.6 E1: a post with a reaction and a reply; E2: a page (its first version comes with it).
        $words = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Probe']]]]];
        $post = app(ProjectPosts::class)->post(app(WorkspaceContext::class), $project->id, $words);
        app(ProjectPosts::class)->react(app(WorkspaceContext::class), $post, '👍', true);
        app(ProjectPosts::class)->reply(app(WorkspaceContext::class), $post, $words);
        app(ProjectDocs::class)->create(app(WorkspaceContext::class), $project->id, 'Probe page', null);
        // M6.6 E3: a form and a response; E4: a pin on a (probe) file with its first comment.
        $form = app(ManageForms::class)->create(app(WorkspaceContext::class), $project->id, 'Probe form', 'en');
        DB::table('form_submissions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'form_id' => $form['id'], 'task_id' => $task, 'client_key' => 'probe-'.Str::random(12), 'reference' => 'F-PROBE001', 'submitter_email' => 'probe@example.test', 'created_at' => now()]);
        $file = (string) DB::table('files')->where('workspace_id', $this->b['id'])->value('id');
        $pin = (string) Str::ulid();
        DB::table('file_pins')->insert(['id' => $pin, 'workspace_id' => $this->b['id'], 'file_id' => $file, 'number' => 1, 'x' => 0.5, 'y' => 0.5, 'created_by' => $this->other, 'created_at' => now(), 'updated_at' => now()]);
        // M6.8 G1: the workspace's Drive switch and a Drive link on a task.
        DB::table('workspace_integrations')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'kind' => 'google_drive', 'enabled' => true, 'allowed_domains' => '["bravo.example"]', 'created_at' => now(), 'updated_at' => now()]);
        // M6.9: an AI request (no content) and the workspace's AI switch.
        DB::table('ai_requests')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'sub' => $this->other, 'status' => 'planned', 'model' => 'fake', 'tool_names' => '["create_task"]', 'change_count' => 1, 'created_at' => now(), 'updated_at' => now()]);
        // M7.6: a personal API key (its hash only).
        DB::table('api_tokens')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'owner_sub' => $this->other, 'name' => 'Probe key', 'prefix' => 'vtk_Prob', 'token_hash' => hash('sha256', 'probe'.Str::random(8)), 'scopes' => '["read"]', 'expires_at' => now()->addDays(90), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('drive_links')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'task_id' => $task, 'provider' => 'google', 'drive_id' => '1BravoBravoBravo0', 'kind' => 'file', 'name' => 'Bravo doc', 'mime' => 'application/vnd.google-apps.document', 'web_view_link' => 'https://docs.google.com/document/d/1BravoBravoBravo0/edit', 'linked_by' => $this->other, 'created_at' => now(), 'updated_at' => now()]);
        // M7.14: a Claude project link on B's task.
        DB::table('claude_project_links')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'task_id' => $task, 'url' => 'https://claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10', 'label' => 'Bravo research', 'created_by' => $this->other, 'created_at' => now(), 'updated_at' => now()]);
        // M7.9: the project's public board link (its token as a hash and a sealed copy).
        app(ManagePublicBoardLinks::class)->enable(app(WorkspaceContext::class), $project->id);
        // M7.10: a CRDT subject on the task's description, one update and one snapshot (bytea).
        // In step with the task's description (its fingerprint): no later change of the task starts a new epoch and drops these rows.
        $fingerprint = (string) DB::selectOne("select md5(coalesce(description::text, '')) as h from tasks where id = ?", [$task])->h;
        DB::table('crdt_subjects')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'subject_type' => 'task_description', 'subject_id' => $task, 'last_seq' => 1, 'canonical_hash' => $fingerprint, 'created_at' => now(), 'updated_at' => now()]);
        DB::insert("insert into crdt_updates (id, workspace_id, subject_type, subject_id, epoch, seq, \"update\", client_update_id, author_sub, created_at) values (?, ?, 'task_description', ?, 1, 1, decode('AQ==', 'base64'), ?, ?, now())", [(string) Str::ulid(), $this->b['id'], $task, (string) Str::uuid(), $this->other]);
        DB::insert("insert into crdt_snapshots (id, workspace_id, subject_type, subject_id, epoch, upto_seq, state, author_sub, created_at) values (?, ?, 'task_description', ?, 1, 1, decode('AQ==', 'base64'), ?, now())", [(string) Str::ulid(), $this->b['id'], $task, $this->other]);
        // M7.7 (ADR-0021): a webhook endpoint and one delivery.
        $endpoint = (string) Str::ulid();
        DB::table('webhook_endpoints')->insert(['id' => $endpoint, 'workspace_id' => $this->b['id'], 'created_by' => $this->other, 'url' => 'https://bravo.example/hook', 'events' => '["task.created"]', 'secret_sealed' => 'sealed', 'secret_prefix' => 'vtwh_probe', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('webhook_deliveries')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'endpoint_id' => $endpoint, 'event_id' => (string) Str::ulid(), 'event_type' => 'task.created', 'payload' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        // M7.8 (ADR-0022): an automation rule and one run.
        $rule = (string) Str::ulid();
        DB::table('automation_rules')->insert(['id' => $rule, 'workspace_id' => $this->b['id'], 'project_id' => $project->id, 'name' => 'Bravo rule', 'created_by' => $this->other, 'trigger' => '{"type":"task.created"}', 'conditions' => '[]', 'actions' => '[{"type":"complete"}]', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('automation_runs')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'rule_id' => $rule, 'event_id' => (string) Str::ulid(), 'task_id' => $task, 'status' => 'success', 'depth' => 1, 'created_at' => now()]);
        // M5.1 (spec 16): the ventPay mirror — a snapshot, one entitlement, one usage counter.
        DB::table('subscriptions_mirror')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'customer_ref' => 'venttask:ws_'.$this->b['id'], 'plan' => 'team', 'access' => 'full', 'synced_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('entitlements')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'key' => 'seats.max', 'value' => 10, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('usage_counters')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'key' => 'storage.bytes', 'value' => 1, 'created_at' => now(), 'updated_at' => now()]);
    });
});

describe('tenant isolation (ADR-0002) — M0.3', function () {
    it('lets a member of workspace A see none of workspace B rows with raw SQL in workspace context', function () {
        $context = app(WorkspaceContextResolver::class)->forWorkspace($this->u, $this->a['slug']);

        expect($context)->not->toBeNull();
        $visible = foreignRowsVisible($context, $this->b['id']);

        expect(array_keys($visible))->toContain('workspaces', 'workspace_members');

        // A table without workspace-B rows would pass vacuously: every tenant table needs a fixture.
        $bContext = app(WorkspaceContextResolver::class)->forWorkspace($this->other, $this->b['slug']);
        foreach (foreignRowsVisible($bContext, $this->b['id']) as $table => $counts) {
            expect($counts['foreign'])->toBeGreaterThan(0, "{$table} has no workspace-B fixture in this test");
        }

        foreach ($visible as $table => $counts) {
            expect($counts['foreign'])->toBe(0, "{$table} leaks workspace B rows");
        }
        expect($visible['workspace_members']['total'])->toBeGreaterThan(0);
    });

    it('lets a member of A see none of B rows in the personal cross-workspace context', function () {
        $context = app(WorkspaceContextResolver::class)->personal($this->u);

        expect($context->workspaceIds)->toBe([$this->a['id']]);
        foreach (foreignRowsVisible($context, $this->b['id']) as $table => $counts) {
            expect($counts['foreign'])->toBe(0, "{$table} leaks workspace B rows");
        }
    });

    it('sees nothing at all when no context is set', function () {
        foreach (tenantTables() as $table) {
            expect(DB::selectOne("select count(*) as c from {$table}")->c)->toBe(0, "{$table} is readable without context");
        }
    });

    it('ignores any client-supplied workspace list (header, query, body)', function () {
        $this->actingAs(UserProfile::query()->findOrFail($this->u));

        $response = $this->json('GET', '/me/workspaces?workspace_ids[]='.$this->b['id'].'&workspace_id='.$this->b['id'], [
            'workspace_ids' => [$this->b['id']],
            'workspace_id' => $this->b['id'],
        ], [
            'X-Workspace-Ids' => $this->b['id'],
            'X-Workspace-Id' => $this->b['id'],
        ]);

        $response->assertOk();
        expect(collect($response->json('workspaces'))->pluck('id')->all())->toBe([$this->a['id']]);
    });

    it('sets app.workspace_ids to exactly the server-computed list, whatever the client sends', function () {
        $probe = fn () => response()->json([
            'setting' => DB::selectOne("select current_setting('app.workspace_ids', true) as v")->v,
            'visible' => array_map(fn ($r) => $r->id, DB::select('select id from workspaces order by id')),
        ]);
        Route::middleware(['web', 'auth', ScopeToMyWorkspaces::class])->match(['GET', 'POST'], '/me/probe-scope', $probe);
        Route::middleware(['web', 'auth', ScopeToWorkspace::class])->match(['GET', 'POST'], '/w/{slug}/probe-scope', $probe);
        $this->actingAs(UserProfile::query()->findOrFail($this->u));

        $hostile = ['workspace_ids' => [$this->b['id']], 'workspace_id' => $this->b['id'], 'app.workspace_ids' => '{'.$this->b['id'].'}'];
        $headers = ['X-Workspace-Ids' => $this->b['id'], 'X-Workspace-Id' => $this->b['id']];
        $query = '?'.http_build_query($hostile);

        foreach (['/me/probe-scope', '/w/'.$this->a['slug'].'/probe-scope'] as $uri) {
            foreach (['GET', 'POST'] as $method) {
                $this->json($method, $uri.$query, $hostile, $headers)
                    ->assertOk()
                    ->assertExactJson(['setting' => '{'.$this->a['id'].'}', 'visible' => [$this->a['id']]]);
            }
        }
    });

    it('cannot widen the scope by setting app.workspace_ids from a client-controlled value', function () {
        $this->actingAs(UserProfile::query()->findOrFail($this->u));

        $this->get('/w/'.$this->b['slug'].'?app.workspace_ids={'.$this->b['id'].'}')->assertNotFound();
    });

    it('runs the app role without BYPASSRLS and not as table owner', function () {
        $role = DB::selectOne('select rolname, rolbypassrls, rolsuper from pg_roles where rolname = current_user');

        expect($role->rolname)->toBe('venttask_app')
            ->and($role->rolbypassrls)->toBeFalse()
            ->and($role->rolsuper)->toBeFalse();

        $owned = DB::selectOne("select count(*) as c from pg_tables where schemaname = 'public' and tableowner = current_user")->c;
        expect($owned)->toBe(0);
    });

    it('has an RLS policy on every table outside the platform allowlist', function () {
        $tables = DB::select(
            "select c.relname, c.relrowsecurity,
                    (select count(*) from pg_policies p where p.schemaname = 'public' and p.tablename = c.relname) as policies
             from pg_class c join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = 'public' and c.relkind = 'r'"
        );

        expect($tables)->not->toBeEmpty();
        foreach ($tables as $table) {
            if (in_array($table->relname, PLATFORM_TABLES, true)) {
                continue;
            }

            $type = DB::selectOne(
                "select data_type, character_maximum_length as len from information_schema.columns
                 where table_schema = 'public' and table_name = ? and column_name = ?",
                [$table->relname, $table->relname === 'workspaces' ? 'id' : 'workspace_id'],
            );
            expect([$type->data_type, $type->len])->toBe(['character', 26], "{$table->relname}: the bpchar[] policy assumes char(26) ULIDs");

            expect($table->relrowsecurity)->toBeTrue("{$table->relname} has RLS disabled")
                ->and($table->policies)->toBeGreaterThan(0, "{$table->relname} has no policy");
        }
    });

    it('keeps the platform allowlist free of tenant data', function () {
        foreach (PLATFORM_TABLES as $table) {
            $hasWorkspaceColumn = DB::selectOne(
                "select count(*) as c from information_schema.columns where table_schema = 'public' and table_name = ? and column_name = 'workspace_id'",
                [$table]
            )->c;
            expect($hasWorkspaceColumn)->toBe(0, "{$table} is allowlisted but carries workspace_id");
        }
    });

    it('refuses to run a queued job without a WorkspaceContext', function () {
        IsolationProbeJob::$ran = false;

        expect(fn () => IsolationProbeJob::dispatchSync(null))->toThrow(MissingWorkspaceContext::class);
        expect(IsolationProbeJob::$ran)->toBeFalse();
    });

    it('gives a queued job its WorkspaceContext for Eloquent too, and releases it afterwards', function () {
        $context = app(WorkspaceContextResolver::class)->forWorkspace($this->u, $this->a['slug']);
        IsolationProbeJob::$models = [];

        IsolationProbeJob::dispatchSync($context);

        expect(IsolationProbeJob::$models)->toBe([$this->a['id']])
            ->and(app()->bound(WorkspaceContext::class))->toBeFalse();
    });

    it('runs a queued job inside the WorkspaceContext it carries', function () {
        $context = app(WorkspaceContextResolver::class)->forWorkspace($this->u, $this->a['slug']);
        IsolationProbeJob::$seen = [];

        IsolationProbeJob::dispatchSync($context);

        expect(IsolationProbeJob::$ran)->toBeTrue()
            ->and(IsolationProbeJob::$seen)->toBe([$this->a['id']]);
    });

    it('returns 404, never 403, for another workspace resource on every route', function () {
        $this->actingAs(UserProfile::query()->findOrFail($this->u));

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'w/{slug}') || str_starts_with($route->uri(), 'api/v1/w/{slug}'));

        expect($routes)->not->toBeEmpty();
        foreach ($routes as $route) {
            // A 404 from a missing child resource would hide a missing scope: assert the middleware itself.
            // Aliases (workspace.scoped) resolved: other modules may not import Tenancy\Http.
            $middleware = app('router')->gatherRouteMiddleware($route);
            // ADR-0026: the one two-workspace action resolves the same way but runs its own scopes
            // (never one transaction for both) — on its allowlisted route names only.
            $phased = in_array(ScopeToWorkspaceInPhases::class, $middleware, true)
                && in_array($route->getName(), ScopeToWorkspaceInPhases::PHASED_ROUTES, true);
            expect(in_array(ScopeToWorkspace::class, $middleware, true) || $phased)->toBeTrue("{$route->uri()} is not workspace-scoped");
        }

        foreach ($routes as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $uri = str_replace('{slug}', $this->b['slug'], $route->uri());
                $uri = preg_replace('/\{[^}]+\}/', '01JAAAAAAAAAAAAAAAAAAAAAAA', $uri);

                $this->json($method, '/'.$uri)->assertNotFound();
                $this->json($method, '/'.str_replace($this->b['slug'], 'no-such-workspace', $uri))->assertNotFound();
            }
        }
    });

    it('keeps the one-running-timer index per person: B\'s timer neither blocks nor shows in A (M6.4)', function () {
        $context = app(WorkspaceContextResolver::class)->forWorkspace($this->u, $this->a['slug']);
        $mine = app(WorkspaceScope::class)->run($context, function () use ($context): array {
            app(CreateProject::class)->handle($context, ['name' => 'Alpha board', 'template' => 'kanban'], 'en');
            $taskId = (string) DB::table('tasks')->where('workspace_id', $this->a['id'])->value('id');

            return [app(TrackTime::class)->start($context, $taskId), DB::table('time_entries')->whereNull('ended_at')->pluck('sub')->all()];
        });
        expect($mine[0]['running'])->toBeTrue()->and($mine[1])->toBe([$this->u]);
        // The owner-role lookup answers only about the sub it is given.
        expect(DB::selectOne('select count(*) as c from venttask_running_timer(?)', [$this->u])->c)->toBe(1)
            ->and(trim((string) DB::selectOne('select workspace_id from venttask_running_timer(?)', [$this->u])->workspace_id))->toBe($this->a['id']);
    });

    it('copies a task between workspaces only for a member of both, and only the target\'s rows are written there (M7.13, both directions)', function () {
        $bTask = (string) Api::inScope($this->b, $this->other, fn () => DB::table('tasks')->where('workspace_id', $this->b['id'])->whereNull('parent_id')->value('id'));
        $this->actingAs(UserProfile::query()->findOrFail($this->u));
        $aTask = $this->postJson('/api/v1/w/'.$this->a['slug'].'/tasks', ['title' => 'Alpha only'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        // A → B by a member of A only: B does not exist for them. B → A: B's slug is not theirs.
        $this->postJson('/api/v1/w/'.$this->a['slug']."/tasks/{$aTask}/copy-to-workspace", ['workspace_id' => $this->b['id']], ['Idempotency-Key' => (string) Str::uuid()])->assertNotFound();
        $this->postJson('/api/v1/w/'.$this->b['slug']."/tasks/{$bTask}/copy-to-workspace", ['workspace_id' => $this->a['id']], ['Idempotency-Key' => (string) Str::uuid()])->assertNotFound();
        // A task of B named under A's slug is not there (the source scope is A's).
        $this->actingAs(UserProfile::query()->findOrFail($this->other));
        $this->postJson('/api/v1/w/'.$this->a['slug']."/tasks/{$bTask}/copy-to-workspace", ['workspace_id' => $this->b['id']], ['Idempotency-Key' => (string) Str::uuid()])->assertNotFound();

        // The member of both: B → A, and A holds the copy under A's id, B nothing new.
        $before = Api::inScope($this->b, $this->other, fn () => DB::table('tasks')->count());
        $copy = $this->postJson('/api/v1/w/'.$this->b['slug']."/tasks/{$bTask}/copy-to-workspace", ['workspace_id' => $this->a['id'], 'options' => ['subtasks' => true, 'description' => true, 'labels' => true, 'custom_fields' => true, 'due_dates' => true]], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->json('data.id');
        expect(trim((string) DB::selectOne('select workspace_id from tasks where id = ?', [$copy])?->workspace_id))->toBe('') // no scope: RLS shows nothing
            ->and(Api::inScope($this->a, $this->other, fn () => trim((string) DB::table('tasks')->where('id', $copy)->value('workspace_id'))))->toBe($this->a['id'])
            ->and(Api::inScope($this->b, $this->other, fn () => DB::table('tasks')->where('id', $copy)->count()))->toBe(0)
            ->and(Api::inScope($this->b, $this->other, fn () => DB::table('tasks')->count()))->toBe($before)
            ->and(Api::inScope($this->a, $this->other, fn () => DB::table('task_labels')->where('task_id', $copy)->pluck('label_id')->all()))->not->toContain(
                Api::inScope($this->b, $this->other, fn () => DB::table('labels')->where('name', 'Probe')->value('id')));
    });

    it('answers the owner-role key lookup only for the exact hash of a live key (M7.6)', function () {
        $token = hash('sha256', 'probe-live');
        app(WorkspaceScope::class)->run(WorkspaceContext::scoped($this->other, $this->b['id'], 'owner'), fn () => DB::table('api_tokens')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $this->b['id'], 'owner_sub' => $this->other, 'name' => 'Live', 'prefix' => 'vtk_Live',
            'token_hash' => $token, 'scopes' => '["read"]', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]));
        // Without a scope the table itself shows nothing; the lookup answers the one exact hash only.
        expect(DB::selectOne('select count(*) as c from api_tokens')->c)->toBe(0)
            ->and(DB::selectOne('select count(*) as c from venttask_api_token_for(?, ?)', [$token, now()])->c)->toBe(1)
            ->and(DB::selectOne('select count(*) as c from venttask_api_token_for(?, ?)', ['%', now()])->c)->toBe(0)
            ->and(DB::selectOne('select count(*) as c from venttask_api_token_for(?, ?)', [substr($token, 0, 63), now()])->c)->toBe(0);
    });

    it('has no users table and no password column', function () {
        expect(DB::selectOne("select count(*) as c from information_schema.tables where table_schema = 'public' and table_name = 'users'")->c)->toBe(0);
        expect(DB::selectOne("select count(*) as c from information_schema.columns where table_schema = 'public' and column_name ilike '%password%'")->c)->toBe(0);
        expect(class_exists('App\\Models\\User'))->toBeFalse();
    });
});

final class IsolationProbeJob implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, Queueable;

    public static bool $ran = false;

    /** @var list<string> */
    public static array $seen = [];

    /** @var list<string> */
    public static array $models = [];

    public function __construct(private readonly ?WorkspaceContext $context) {}

    public function workspaceContext(): ?WorkspaceContext
    {
        return $this->context;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new WithWorkspaceContext];
    }

    public function handle(): void
    {
        self::$ran = true;
        self::$seen = array_map(fn ($r) => $r->id, DB::select('select id from workspaces'));
        self::$models = IsolationProbeMember::query()->distinct()->pluck('workspace_id')->all();
    }
}

final class IsolationProbeMember extends Model
{
    use BelongsToWorkspace;

    protected $table = 'workspace_members';
}

final class IsolationProbeUndo implements Undoable
{
    public function undo(array $payload, WorkspaceContext $context): void {}
}
