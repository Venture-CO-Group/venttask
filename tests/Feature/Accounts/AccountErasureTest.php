<?php

declare(strict_types=1);

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Accounts\Infrastructure\SsoOrganizations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;
use Tests\Support\Tenancy;

/*
 * spec 18 / HUMAN-QUEUE H33: ventSSO erases an account (DSAR) and tells ventTask with a signed
 * webhook. The person's name and address leave; what they wrote stays with the workspace under
 * "Deleted user"; every row that was only theirs goes. A removal from an organisation in ventSSO
 * takes effect at once.
 *
 * The effects run on the owner connection across workspaces (like the prune commands), so this
 * test commits its own rows and cleans them up — no DatabaseTransactions.
 */
const HOOK_SECRET = 'whsec_test_only_not_a_secret';

beforeEach(function () {
    config(['services.ventsso.webhook_secret' => HOOK_SECRET]);
});

/** POSTs a ventSSO webhook, signed like ventSSO signs it (HMAC-SHA256 over "<t>.<raw body>"). */
function hook(object $test, string $type, array $data, ?int $at = null, ?string $secret = null, ?string $id = null)
{
    $id ??= (string) Str::ulid();
    $body = json_encode(['id' => $id, 'type' => $type, 'created_at' => now()->toIso8601String(), 'data' => $data], JSON_THROW_ON_ERROR);
    $t = $at ?? time();
    $signature = 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, $secret ?? HOOK_SECRET);

    return $test->call('POST', '/hooks/ventsso', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_VENTSSO_EVENT' => $type,
        'HTTP_X_VENTSSO_DELIVERY' => $id,
        'HTTP_X_VENTSSO_SIGNATURE' => $signature,
    ], $body);
}

it('refuses an unsigned, a wrongly signed and a stale delivery, and anything while no secret is set', function () {
    $sub = Tenancy::sub();
    expect(hook($this, 'user.deleted', ['user' => $sub], secret: 'whsec_wrong')->status())->toBe(401)
        ->and(hook($this, 'user.deleted', ['user' => $sub], at: time() - 301)->status())->toBe(401)
        ->and($this->call('POST', '/hooks/ventsso', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->status())->toBe(401);

    config(['services.ventsso.webhook_secret' => '']);
    expect(hook($this, 'webhook.test', ['endpoint_id' => '1'])->status())->toBe(404);
});

it('answers a test delivery and ignores events it does not know', function () {
    expect(hook($this, 'webhook.test', ['endpoint_id' => '1'])->status())->toBe(204)
        ->and(hook($this, 'user.mfa.enabled', ['user' => '1'])->status())->toBe(204);
});

it('erases an account: name and address go, its own rows go, what it wrote stays as "Deleted user"', function () {
    $t = Api::team();
    $gone = $t['member2'];
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Kept', 'visibility' => 'private'], Api::key())->assertCreated()->json('data.id');
    Api::addToProject($ws, $t['owner'], $project, $gone, 'editor');
    $task = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Stays', 'project_id' => $project, 'assignee_sub' => $gone], Api::key())->assertCreated()->json('data.id');
    // Someone else's saved filter names the person.
    $this->putJson(Api::url($ws, "projects/{$project}/view-preferences"), ['filter' => ['assignees' => [$gone, $t['owner']]], 'lanes' => ['by' => 'assignee', 'collapsed' => [$gone, 'none']]])->assertSuccessful();

    $this->actingAs(Api::user($gone));
    // The person's own saved view names themselves (M5 review: this once locked the erasure).
    $this->putJson(Api::url($ws, "projects/{$project}/view-preferences"), ['filter' => ['assignees' => [$gone]]])->assertSuccessful();
    $this->postJson(Api::url($ws, "tasks/{$task}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'My words stay']]]]]], Api::key())->assertCreated();
    $this->putJson(Api::url($ws, "tasks/{$task}/my-day"), ['date' => now()->toDateString()])->assertSuccessful();
    // M6.1: their favourites, sidebar order and recently opened items.
    $this->putJson(Api::url($ws, "favorites/{$project}"))->assertNoContent();
    $this->putJson(Api::url($ws, 'sidebar/preferences'), ['project_order' => [$project]])->assertOk();
    $this->putJson(Api::url($ws, "recent/tasks/{$task}"))->assertNoContent();
    // M6.3 N8: their capacity.
    $this->putJson(Api::url($ws, "capacity/{$gone}"), ['hours_per_week' => 30])->assertOk();
    // M6.4 T5: their time — a noted entry (the minutes stay, the note goes) and a running timer (goes).
    $this->postJson(Api::url($ws, "tasks/{$task}/time-entries"), ['minutes' => 30, 'note' => 'Called the client'], Api::key())->assertCreated();
    $this->postJson(Api::url($ws, "tasks/{$task}/timer"), [], Api::key())->assertCreated();
    // M6.7 E5: a browser that takes their pushes.
    $this->putJson('/api/v1/me/push/subscription', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/erased-device', 'keys' => ['p256dh' => str_repeat('B', 87), 'auth' => str_repeat('a', 22)]])->assertOk();
    // M6.8 I1 / I2: their calendar feed and e-mail-to-task address.
    $feed = (string) $this->postJson(Api::url($ws, 'me/integrations/calendar'), [], Api::key())->assertCreated()->json('data.calendar.url');
    config(['venttask.features.mail_in' => true]);
    $this->postJson(Api::url($ws, 'me/integrations/email'), [], Api::key())->assertCreated();
    // M7.6: a personal API key.
    $apiKey = (string) $this->postJson(Api::url($ws, 'api-tokens'), ['name' => 'Script', 'scope' => 'read'], Api::key())->assertCreated()->json('token');
    // Someone else mentions them by name.
    $this->actingAs(Api::user($t['owner']));
    $name = (string) DB::table('user_profiles')->where('sub', $gone)->value('name');
    $this->postJson(Api::url($ws, "tasks/{$task}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => ['id' => $gone, 'label' => $name]], ['type' => 'text', 'text' => ' please check']]]]]], Api::key())->assertCreated();
    // M6.6 E1, E2: a post and a page mention them too; they wrote a post and saved a page.
    $mention = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => ['id' => $gone, 'label' => $name]], ['type' => 'text', 'text' => ' owns this']]]]];
    $this->postJson(Api::url($ws, "projects/{$project}/posts"), ['body' => $mention], Api::key())->assertCreated();
    $page = $this->postJson(Api::url($ws, "projects/{$project}/docs"), ['title' => 'Plan'], Api::key())->assertCreated()->json('data.id');
    $this->patchJson(Api::url($ws, "docs/{$page}"), ['body' => ['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Who']]], ...$mention['content']]]], Api::ifMatch(1))->assertOk();
    // A project status update names them as well (final M6 review, S2).
    $status = $this->postJson(Api::url($ws, "projects/{$project}/status-updates"), ['status' => 'at_risk', 'body' => $mention], Api::key())->assertCreated()->json('data.id');
    $this->actingAs(Api::user($gone));
    $this->postJson(Api::url($ws, "projects/{$project}/posts"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'My post stays']]]]]], Api::key())->assertCreated();
    $this->patchJson(Api::url($ws, "docs/{$page}"), ['title' => 'Plan v2'], Api::ifMatch(2))->assertOk();
    $this->actingAs(Api::user($t['owner']));

    $owner = DB::connection('pgsql_owner');
    // M6.9: a request they made to the AI assistant (no content, but their sub).
    $aiRequest = (string) Str::ulid();
    $owner->table('ai_requests')->insert(['id' => $aiRequest, 'workspace_id' => $ws['id'], 'sub' => $gone, 'status' => 'planned', 'tool_names' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    try {
        expect(hook($this, 'user.deleted', ['user' => $gone])->status())->toBe(204);
        // The web request only queued it; the owner-role scheduler command carries it out.
        expect($owner->table('workspace_members')->where('sub', $gone)->count())->toBe(1);
        $this->artisan('accounts:erase-pending')->assertSuccessful();

        $profile = $owner->table('user_profiles')->where('sub', $gone)->first();
        expect($profile->name)->toBeNull()->and($profile->email)->toBeNull()->and($profile->erased_at)->not->toBeNull()
            ->and(app(ProfileNames::class)->of([$gone])[$gone])->toBe('Deleted user')
            ->and($owner->table('workspace_members')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('project_members')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('my_day_entries')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('notification_preferences')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('push_subscriptions')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('calendar_feeds')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('inbound_addresses')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('api_tokens')->where('owner_sub', $gone)->count())->toBe(0)
            ->and($this->getJson(Api::url($ws, 'projects'), ['Authorization' => 'Bearer '.$apiKey])->getStatusCode())->toBe(401)
            ->and($this->get((string) parse_url($feed, PHP_URL_PATH))->getStatusCode())->toBe(404)
            ->and($owner->table('idempotency_keys')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('favorites')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('sidebar_preferences')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('recent_items')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('member_capacity')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('time_entries')->where('sub', $gone)->count())->toBe(1)
            ->and($owner->table('time_entries')->where('sub', $gone)->value('note'))->toBeNull()
            ->and((int) $owner->table('time_entries')->where('sub', $gone)->value('minutes'))->toBe(30)
            // the workspace keeps what they wrote and the task they had
            ->and($owner->table('comments')->where('author_sub', $gone)->count())->toBe(1)
            ->and((string) $owner->table('comments')->where('author_sub', $t['owner'])->value('body_text'))->toBe('@Deleted user please check')
            // M6.6: their post and their save stay as "Deleted user"; mentions of them are relabelled.
            ->and($owner->table('project_posts')->where('author_sub', $gone)->count())->toBe(1)
            ->and((string) $owner->table('project_posts')->where('author_sub', $t['owner'])->value('body_text'))->toBe('@Deleted user owns this')
            ->and((string) $owner->table('project_docs')->where('id', $page)->value('updated_by'))->toBe($gone)
            ->and((string) $owner->table('project_docs')->where('id', $page)->value('body_text'))->toBe("Who\n@Deleted user owns this")
            ->and($owner->table('project_doc_versions')->where('doc_id', $page)->whereRaw('body::text like ?', ['%'.$name.'%'])->count())->toBe(0)
            ->and((string) $owner->table('project_status_updates')->where('id', $status)->value('body'))->not->toContain($name)->toContain('Deleted user')
            ->and($owner->table('ai_requests')->where('id', $aiRequest)->value('sub'))->toBeNull()
            ->and($owner->table('ai_requests')->where('id', $aiRequest)->exists())->toBeTrue()
            ->and($owner->table('account_erasures')->where('sub', $gone)->value('email'))->toBeNull()
            ->and(trim((string) $owner->table('tasks')->where('id', $task)->value('title')))->toBe('Stays');
        $filters = $owner->table('view_preferences')->where('project_id', $project)->pluck('preferences')->map(fn ($p) => json_decode((string) $p, true)['filter']['assignees'] ?? [])->flatten()->all();
        expect($filters)->not->toContain($gone)->toContain($t['owner']);
        // M6.3 N1: a collapsed swimlane named them too.
        $lanes = json_decode((string) $owner->table('view_preferences')->where('project_id', $project)->where('sub', $t['owner'])->value('board'), true);
        expect($lanes['lanes']['collapsed'])->toBe(['none']);

        // A session still open for the erased account ends at the next request.
        $this->actingAs(UserProfile::query()->findOrFail($gone))->get('/me/workspaces')->assertRedirect(route('login'));
    } finally {
        $owner->table('comments')->where('workspace_id', $ws['id'])->delete();
        $owner->table('project_posts')->where('workspace_id', $ws['id'])->delete();
        $owner->table('project_docs')->where('workspace_id', $ws['id'])->delete();
        $owner->table('project_status_updates')->where('workspace_id', $ws['id'])->delete();
        $owner->table('ai_requests')->where('workspace_id', $ws['id'])->delete();
        $owner->table('activities')->where('workspace_id', $ws['id'])->delete();
        $owner->table('view_preferences')->where('workspace_id', $ws['id'])->delete();
        foreach (['favorites', 'sidebar_preferences', 'recent_items', 'member_capacity', 'time_entries'] as $table) {
            $owner->table($table)->where('workspace_id', $ws['id'])->delete();
        }
        $owner->table('calendar_feeds')->where('sub', $gone)->delete();
        $owner->table('inbound_addresses')->where('sub', $gone)->delete();
        $owner->table('api_tokens')->where('workspace_id', $ws['id'])->delete();
    }
});

it('M6.13 (H19): leaves no personal reference behind — followers, mentions, reactions, form and field assignees, personal templates, open assignments', function () {
    $t = Api::team();
    $gone = $t['member2'];
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Kept', 'visibility' => 'workspace'], Api::key())->assertCreated()->json('data.id');
    $open = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Open', 'project_id' => $project, 'assignee_sub' => $gone], Api::key())->assertCreated()->json('data.id');
    $done = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Done', 'project_id' => $project, 'assignee_sub' => $gone], Api::key())->assertCreated()->json('data.id');
    // M7.2a (ADR-0027): on a task with several assignees only their row goes; the next one steps up.
    $together = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Together', 'project_id' => $project], Api::key())->assertCreated()->json('data.id');
    $this->putJson(Api::url($ws, "tasks/{$together}/assignees"), ['assignees' => [$gone, $t['admin']]], Api::ifMatch(1))->assertOk();
    $comment = $this->postJson(Api::url($ws, "tasks/{$open}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]]]], Api::key())->assertCreated()->json('data.id');
    $post = $this->postJson(Api::url($ws, "projects/{$project}/posts"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'News']]]]]], Api::key())->assertCreated()->json('data.id');

    $owner = DB::connection('pgsql_owner');
    $wid = $ws['id'];
    $owner->table('tasks')->where('id', $done)->update(['completed_at' => now()]);
    $owner->table('task_followers')->insertOrIgnore(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'task_id' => $open, 'sub' => $gone]);
    $owner->table('mentions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'comment_id' => $comment, 'task_id' => $open, 'sub' => $gone]);
    $owner->table('comment_reactions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'comment_id' => $comment, 'sub' => $gone, 'emoji' => '👍']);
    $owner->table('post_reactions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'post_id' => $post, 'sub' => $gone, 'emoji' => '🎉']);
    $owner->table('account_org_guests')->insert(['org_id' => (string) $ws['org_id'], 'sub' => $gone, 'created_at' => now()]);
    $owner->table('user_profiles')->where('sub', $gone)->update(['sso_organizations' => '[]', 'sso_organizations_at' => now(), 'sso_locale' => 'hu', 'sso_timezone' => 'Europe/Budapest']);
    $field = (string) Str::ulid();
    $owner->table('custom_fields')->insert(['id' => $field, 'workspace_id' => $wid, 'project_id' => $project, 'name' => 'Reviewer', 'type' => 'person', 'position' => 'a', 'created_by' => $t['owner'], 'created_at' => now(), 'updated_at' => now()]);
    $owner->table('task_field_values')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'task_id' => $open, 'field_id' => $field, 'value_sub' => $gone, 'created_at' => now(), 'updated_at' => now()]);
    $form = (string) Str::ulid();
    $owner->table('forms')->insert(['id' => $form, 'workspace_id' => $wid, 'project_id' => $project, 'assignee_sub' => $gone, 'name' => 'Intake', 'questions' => '[]', 'token_hash' => str_repeat('a', 64), 'token_encrypted' => 'x', 'created_by' => $t['owner'], 'created_at' => now(), 'updated_at' => now()]);
    $template = fn (string $scope, string $by): string => tap((string) Str::ulid(), fn (string $id) => $owner->table('project_templates')->insert(['id' => $id, 'workspace_id' => $wid, 'kind' => 'project', 'scope' => $scope, 'owner_sub' => $by, 'name' => 'T', 'version' => 1, 'payload' => '{}', 'preview' => '{}', 'created_at' => now(), 'updated_at' => now()]));
    $personal = $template('personal', $gone);
    $shared = $template('workspace', $gone);
    $othersPersonal = $template('personal', $t['owner']);
    $openVersion = (int) $owner->table('tasks')->where('id', $open)->value('version');

    try {
        expect(hook($this, 'user.deleted', ['user' => $gone])->status())->toBe(204);
        $this->artisan('accounts:erase-pending')->assertSuccessful();

        expect($owner->table('task_followers')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('mentions')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('comment_reactions')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('post_reactions')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('account_org_guests')->where('sub', $gone)->count())->toBe(0)
            ->and($owner->table('task_field_values')->where('value_sub', $gone)->count())->toBe(0)
            ->and($owner->table('forms')->where('id', $form)->value('assignee_sub'))->toBeNull()
            ->and($owner->table('project_templates')->where('id', $personal)->exists())->toBeFalse()
            // a workspace template stays with the workspace (its author shows as "Deleted user")
            ->and($owner->table('project_templates')->where('id', $shared)->exists())->toBeTrue()
            ->and($owner->table('project_templates')->where('id', $othersPersonal)->exists())->toBeTrue()
            // open work is unassigned; its version moves on once per write (the unassignment, the emptied person field)
            ->and($owner->table('tasks')->where('id', $open)->value('assignee_sub'))->toBeNull()
            ->and((int) $owner->table('tasks')->where('id', $open)->value('version'))->toBe($openVersion + 2)
            ->and($owner->table('tasks')->where('id', $done)->value('assignee_sub'))->toBe($gone)
            ->and($owner->table('task_assignees')->where('task_id', $open)->count())->toBe(0)
            ->and($owner->table('task_assignees')->where('task_id', $done)->pluck('sub')->all())->toBe([$gone])
            ->and($owner->table('task_assignees')->where('task_id', $together)->orderBy('position')->pluck('sub')->all())->toBe([$t['admin']])
            ->and($owner->table('tasks')->where('id', $together)->value('assignee_sub'))->toBe($t['admin']);
        $profile = $owner->table('user_profiles')->where('sub', $gone)->first();
        expect($profile->sso_organizations)->toBeNull()->and($profile->sso_organizations_at)->toBeNull()
            ->and($profile->sso_locale)->toBeNull()->and($profile->sso_timezone)->toBeNull();

        // Review B2: the unassignment and the emptied field are audited (system actor, reason) and
        // announced through the outbox (search index, dashboard cache, realtime) — once per task.
        $unassigned = $owner->table('audit_logs')->where('action', 'task.unassigned')->where('subject_id', $open)->first();
        expect($unassigned)->not->toBeNull()
            ->and($unassigned->actor_sub)->toBe('system:erasure')
            ->and($unassigned->workspace_id)->toBe($wid)
            ->and(json_decode((string) $unassigned->after, true))->toMatchArray(['assignee_sub' => null, 'reason' => 'account_erased'])
            ->and($owner->table('audit_logs')->where('action', 'task.unassigned')->where('subject_id', $done)->exists())->toBeFalse();
        // Re-review nit: the form's assignee too.
        $form_audit = $owner->table('audit_logs')->where('action', 'form.assignee_cleared')->where('subject_id', $form)->first();
        expect($form_audit)->not->toBeNull()->and($form_audit->actor_sub)->toBe('system:erasure')->and($form_audit->workspace_id)->toBe($wid)
            ->and(json_decode((string) $form_audit->after, true))->toMatchArray(['assignee_sub' => null, 'reason' => 'account_erased']);
        $cleared = $owner->table('audit_logs')->where('action', 'task.field_cleared')->where('subject_id', $open)->first();
        expect($cleared)->not->toBeNull()->and($cleared->actor_sub)->toBe('system:erasure')
            ->and(json_decode((string) $cleared->after, true))->toMatchArray(['field_id' => $field, 'reason' => 'account_erased']);
        $events = $owner->table('outbox')->whereRaw("payload->>'task_id' = ?", [$open])->whereRaw("payload->>'actor_sub' = 'system:erasure'")->pluck('event')->all();
        expect(collect($events)->filter(fn ($e) => str_ends_with((string) $e, 'TaskChanged'))->count())->toBe(1)
            ->and(collect($events)->filter(fn ($e) => str_ends_with((string) $e, 'TaskFieldsChanged'))->count())->toBe(1);
        $changed = $owner->table('outbox')->whereRaw("payload->>'task_id' = ?", [$open])->whereRaw("payload->>'actor_sub' = 'system:erasure'")->where('event', 'like', '%TaskChanged')->value('payload');
        // The erased account is told nothing (no former subs to notify).
        expect(json_decode((string) $changed, true))->toMatchArray(['kind' => 'updated', 'fields' => ['assignee_sub', 'assignees'], 'values' => ['assignee_sub' => null, 'assignees' => [], 'assignees_added' => []], 'former_subs' => []]);
    } finally {
        $owner->table('outbox')->whereRaw("payload->>'actor_sub' = 'system:erasure'")->delete();
        foreach (['forms', 'project_templates', 'custom_fields', 'comments', 'project_posts', 'activities'] as $table) {
            $owner->table($table)->where('workspace_id', $wid)->delete();
        }
        $owner->table('account_org_guests')->where('sub', $gone)->delete();
    }
});

it('spec 18: empties the stored webhook bodies that name the erased person (member.joined, comment author), whoever they were built for', function () {
    $t = Api::team();
    $gone = $t['member2'];
    $wid = $t['ws']['id'];
    $owner = DB::connection('pgsql_owner');
    $endpoint = (string) Str::ulid();
    $owner->table('webhook_endpoints')->insert(['id' => $endpoint, 'workspace_id' => $wid, 'created_by' => $t['owner'], 'url' => 'https://hooks.example.com/in', 'events' => '["member.joined"]', 'secret_sealed' => 'x', 'secret_prefix' => 'whsec_', 'created_at' => now(), 'updated_at' => now()]);
    $delivery = fn (string $status, string $body): string => tap((string) Str::ulid(), fn (string $id) => $owner->table('webhook_deliveries')->insert([
        'id' => $id, 'workspace_id' => $wid, 'endpoint_id' => $endpoint, 'event_id' => (string) Str::ulid(), 'event_type' => 'member.joined', 'status' => $status,
        'attempts' => 0, 'next_attempt_at' => $status === 'pending' ? now() : null, 'payload' => $body, 'built_for' => $t['owner'], 'created_at' => now(), 'updated_at' => now(),
    ]));
    $joined = $delivery('pending', json_encode(['type' => 'member.joined', 'data' => ['sub' => $gone, 'name' => 'Gone Person', 'role' => 'member']], JSON_THROW_ON_ERROR));
    $comment = $delivery('succeeded', json_encode(['type' => 'comment.created', 'data' => ['author' => ['sub' => $gone, 'name' => 'Gone Person']]], JSON_THROW_ON_ERROR));
    $other = $delivery('pending', json_encode(['type' => 'member.joined', 'data' => ['sub' => $t['admin'], 'name' => 'Someone Else']], JSON_THROW_ON_ERROR));

    try {
        expect(hook($this, 'user.deleted', ['user' => $gone])->status())->toBe(204);
        $this->artisan('accounts:erase-pending')->assertSuccessful();

        $row = fn (string $id) => $owner->table('webhook_deliveries')->where('id', $id)->first();
        expect($row($joined)->payload)->toBeNull()->and($row($joined)->status)->toBe('failed')->and($row($joined)->next_attempt_at)->toBeNull()
            ->and($row($comment)->payload)->toBeNull()->and($row($comment)->status)->toBe('succeeded')
            ->and($row($other)->payload)->not->toBeNull()->and($row($other)->status)->toBe('pending');
    } finally {
        $owner->table('webhook_deliveries')->where('endpoint_id', $endpoint)->delete();
        $owner->table('webhook_endpoints')->where('id', $endpoint)->delete();
    }
});

it('M6.13 review B1: erases a member who never signed in (mirrored from ventSSO, no profile) — membership, assignment, follower, field value, mention', function () {
    $t = Api::team();
    $ws = $t['ws'];
    $wid = $ws['id'];
    $gone = Tenancy::sub(); // an organisation member mirrored by DirectoryMembershipMirror: no user_profiles row
    $owner = DB::connection('pgsql_owner');
    $owner->table('workspace_members')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'sub' => $gone, 'role' => 'member', 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Mirrored', 'visibility' => 'workspace'], Api::key())->assertCreated()->json('data.id');
    $task = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Theirs', 'project_id' => $project, 'assignee_sub' => $gone], Api::key())->assertCreated()->json('data.id');
    $comment = $this->postJson(Api::url($ws, "tasks/{$task}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hi']]]]]], Api::key())->assertCreated()->json('data.id');
    $owner->table('task_followers')->insertOrIgnore(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'task_id' => $task, 'sub' => $gone]);
    $owner->table('mentions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'comment_id' => $comment, 'task_id' => $task, 'sub' => $gone]);
    $field = (string) Str::ulid();
    $owner->table('custom_fields')->insert(['id' => $field, 'workspace_id' => $wid, 'project_id' => $project, 'name' => 'Owner', 'type' => 'person', 'position' => 'a', 'created_by' => $t['owner'], 'created_at' => now(), 'updated_at' => now()]);
    $owner->table('task_field_values')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'task_id' => $task, 'field_id' => $field, 'value_sub' => $gone, 'created_at' => now(), 'updated_at' => now()]);
    expect($owner->table('user_profiles')->where('sub', $gone)->exists())->toBeFalse();

    try {
        expect(hook($this, 'user.deleted', ['user' => $gone])->status())->toBe(204)
            ->and($owner->table('account_erasures')->where('sub', $gone)->exists())->toBeTrue();
        $this->artisan('accounts:erase-pending')->assertSuccessful();

        expect($owner->table('workspace_members')->where('sub', $gone)->exists())->toBeFalse()
            ->and($owner->table('tasks')->where('id', $task)->value('assignee_sub'))->toBeNull()
            ->and($owner->table('task_followers')->where('sub', $gone)->exists())->toBeFalse()
            ->and($owner->table('task_field_values')->where('value_sub', $gone)->exists())->toBeFalse()
            ->and($owner->table('mentions')->where('sub', $gone)->exists())->toBeFalse()
            // still no profile is made up for them
            ->and($owner->table('user_profiles')->where('sub', $gone)->exists())->toBeFalse();
    } finally {
        foreach (['custom_fields', 'comments', 'activities'] as $table) {
            $owner->table($table)->where('workspace_id', $wid)->delete();
        }
        $owner->table('workspace_members')->where('sub', $gone)->delete();
        $owner->table('account_erasures')->where('sub', $gone)->delete();
    }
});

it('M6.13 (H19): queues nothing for someone with no row here at all (no profile, membership or guest mark)', function () {
    $stranger = Tenancy::sub();

    expect(hook($this, 'user.deleted', ['user' => $stranger])->status())->toBe(204)
        ->and(DB::connection('pgsql_owner')->table('account_erasures')->where('sub', $stranger)->exists())->toBeFalse()
        ->and(DB::table('user_profiles')->where('sub', $stranger)->exists())->toBeFalse()
        ->and(DB::connection('pgsql_owner')->table('audit_logs')->where('subject_id', $stranger)->where('action', 'account.erased')->exists())->toBeFalse();
});

it('processes a delivery once, however often it arrives', function () {
    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    $id = (string) Str::ulid();

    expect(hook($this, 'user.deleted', ['user' => $sub], id: $id)->status())->toBe(204);
    DB::connection('pgsql_owner')->table('user_profiles')->where('sub', $sub)->update(['name' => 'Back again']);
    expect(hook($this, 'user.deleted', ['user' => $sub], id: $id)->status())->toBe(204)
        ->and(DB::connection('pgsql_owner')->table('user_profiles')->where('sub', $sub)->value('name'))->toBe('Back again');
});

it('removes a membership ventSSO just ended, without waiting for the next sync', function () {
    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    $ws = Tenancy::workspace('Gamma', [$sub => 'member', Tenancy::sub() => 'owner']);
    Tenancy::directory()->removeMember($ws['org_id'], $sub);

    expect(hook($this, 'organization.member.removed', ['organization_id' => $ws['org_id'], 'user' => $sub, 'role' => 'member', 'status' => 'removed'])->status())->toBe(204)
        ->and(DB::connection('pgsql_owner')->table('workspace_members')->where('sub', $sub)->where('workspace_id', $ws['id'])->exists())->toBeFalse();
});

it('security SHOULD-1: ignores every event but user.deleted for an erased account — a late retry never brings a membership back', function () {
    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    $ws = Tenancy::workspace('Delta', [$sub => 'member', Tenancy::sub() => 'owner']);
    $owner = DB::connection('pgsql_owner');

    expect(hook($this, 'user.deleted', ['user' => $sub])->status())->toBe(204);
    $this->artisan('accounts:erase-pending')->assertSuccessful();
    expect($owner->table('workspace_members')->where('sub', $sub)->exists())->toBeFalse();

    // ventSSO retries deliveries made before the deletion (its directory still lists the person here).
    foreach ([
        ['organization.member.added', ['organization_id' => $ws['org_id'], 'user' => $sub, 'role' => 'member']],
        ['organization.member.role_changed', ['organization_id' => $ws['org_id'], 'user' => $sub, 'role' => 'admin']],
        ['user.updated', ['user' => $sub, 'fields' => ['name']]],
    ] as [$type, $data]) {
        expect(hook($this, $type, $data)->status())->toBe(204);
    }

    $profile = $owner->table('user_profiles')->where('sub', $sub)->first();
    expect($owner->table('workspace_members')->where('sub', $sub)->exists())->toBeFalse()
        ->and($profile->sso_organizations)->toBeNull()
        ->and($profile->name)->toBeNull()
        ->and(app(SsoOrganizations::class)->of($sub))->toBe([]);

    // A profile-less erased account (queued only): the same.
    $mirrored = Tenancy::sub();
    $owner->table('account_erasures')->insert(['sub' => $mirrored, 'requested_at' => now(), 'done_at' => now()]);
    Tenancy::directory()->changeRole($ws['org_id'], $mirrored, 'member'); // the Fake's directory lists them
    expect(hook($this, 'organization.member.added', ['organization_id' => $ws['org_id'], 'user' => $mirrored, 'role' => 'member'])->status())->toBe(204)
        ->and($owner->table('workspace_members')->where('sub', $mirrored)->exists())->toBeFalse();
    $owner->table('account_erasures')->whereIn('sub', [$mirrored])->delete();
});

it('keeps a membership when ventSSO reports a role change without a role (per-app roles changed)', function () {
    // Incident 2026-12-02: assigning per-app (client) roles in ventSSO sends
    // organization.member.role_changed with no `role`; that must never read as "left the organisation".
    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    DB::connection('pgsql_owner')->table('user_profiles')->where('sub', $sub)
        ->update(['sso_organizations' => json_encode([['id' => '41', 'name' => 'Acme', 'role' => 'admin']])]);
    $organisations = app(SsoOrganizations::class);

    expect(hook($this, 'organization.member.role_changed', ['organization_id' => 41, 'user' => $sub])->status())->toBe(204)
        ->and($organisations->of($sub))->toBe([['org_id' => '41', 'name' => 'Acme', 'role' => 'admin']]);

    // A role change that does carry a role still applies it.
    expect(hook($this, 'organization.member.role_changed', ['organization_id' => 41, 'user' => $sub, 'role' => 'member'])->status())->toBe(204)
        ->and($organisations->of($sub)[0]['role'] ?? null)->toBe('member');

    DB::connection('pgsql_owner')->table('user_profiles')->where('sub', $sub)->delete();
});

it('queues the erasure with the app role alone: the web container has no owner credentials', function () {
    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    config(['database.connections.pgsql_owner.password' => 'not-the-password']);
    DB::purge('pgsql_owner');
    try {
        expect(hook($this, 'user.deleted', ['user' => $sub])->status())->toBe(204)
            ->and(DB::table('user_profiles')->where('sub', $sub)->value('erased_at'))->not->toBeNull()
            ->and(DB::table('account_erasures')->where('sub', $sub)->whereNull('done_at')->exists())->toBeTrue();
    } finally {
        config(['database.connections.pgsql_owner.password' => env('DB_OWNER_PASSWORD')]);
        DB::purge('pgsql_owner');
    }
});

it('hands a workspace whose only owner was erased to its longest-standing admin', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    hook($this, 'user.deleted', ['user' => $t['owner']]);
    $this->artisan('accounts:erase-pending')->assertSuccessful();

    $owner = DB::connection('pgsql_owner');
    expect($owner->table('workspace_members')->where('workspace_id', $t['ws']['id'])->where('role', 'owner')->pluck('sub')->all())->toBe([$t['admin']])
        ->and($owner->table('audit_logs')->where('workspace_id', $t['ws']['id'])->where('action', 'member.ownership_transferred')->exists())->toBeTrue();
});
