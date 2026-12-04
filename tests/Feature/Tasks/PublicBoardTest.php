<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Platform\Infrastructure\Logging\RedactSecretPaths;
use App\Modules\Tasks\Application\Actions\ForgetErasedPublicBoardLinks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.9 — the read-only public board link (ADR-0023; Figma 167:26634 + dev notes 1–5). The project
 * admin turns it on, copies it again later, chooses what shows (assignees off by default, initials
 * only; due dates; labels), regenerates it (the old link 404 at once, Undo) and turns it off (Undo).
 * Not for a private project, not when the workspace admin switched public links off. The page at
 * /b/{token} shows an allowlisted projection only; every failure is one and the same 404.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-02 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    DB::table('user_profiles')->where('sub', $this->t['member'])->update(['name' => 'Anna Kovács']);
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'template' => 'kanban'], Api::key())->json('data');
    $this->sections = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('sections')->where('project_id', $this->project['id'])->orderBy('position')->get(['id', 'name'])->map(fn ($s) => ['id' => trim((string) $s->id), 'name' => (string) $s->name])->all());
});

function pbUrl(object $test, string $path = ''): string
{
    return Api::url($test->ws, "projects/{$test->project['id']}/public-link".$path);
}

function pbEnable(object $test): array
{
    return $test->postJson(pbUrl($test), [], Api::key())->assertCreated()->json('data');
}

function pbToken(array $data): string
{
    $url = (string) ($data['link']['url'] ?? '');

    return substr($url, strrpos($url, '/') + 1);
}

function pbTask(object $test, string $title, array $extra = []): array
{
    return $test->postJson(Api::url($test->ws, 'tasks'), ['title' => $title, 'project_id' => $test->project['id'], 'section_id' => $test->sections[0]['id'], ...$extra], Api::key())->assertCreated()->json('data');
}

function pbPage(object $test, string $token): TestResponse
{
    auth()->logout();

    return $test->get("/b/{$token}");
}

describe('erasure — spec 18', function () {
    it('forgets who turned the link on when the account is erased; the link keeps working', function () {
        $token = pbToken(pbEnable($this));
        expect(collect(Event::getRawListeners()[AccountErased::class] ?? [])->contains(fn ($l) => $l === [ForgetErasedPublicBoardLinks::class, 'handle']))->toBeTrue();
        // The listener works on the owner connection across workspaces; here it shares the test's connection and transaction.
        DB::purge('pgsql_owner');
        app('db')->extend('pgsql_owner', fn () => DB::connection('pgsql'));
        $creator = (string) Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('public_board_links')->where('project_id', $this->project['id'])->value('created_by'));
        Api::inScope($this->ws, $this->t['owner'], fn () => app(ForgetErasedPublicBoardLinks::class)->handle(new AccountErased($creator, null, null)));
        $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('public_board_links')->where('project_id', $this->project['id'])->first());
        expect($row)->not->toBeNull()->and($row->created_by)->toBeNull();
        pbPage($this, $token)->assertOk();
    });
});

describe('the share dialog — dev notes 1–3', function () {
    it('turns the link on for the project admin: a 43-character token, shown again later, stored only as a hash and a sealed copy, audited', function () {
        $state = $this->getJson(pbUrl($this))->assertOk()->json('data');
        expect($state)->toMatchArray(['available' => true, 'reason' => null, 'link' => null]);

        $data = pbEnable($this);
        $token = pbToken($data);
        expect($data['link']['url'])->toMatch('#/b/[A-Za-z0-9_-]{43}$#')
            ->and($data['link']['options'])->toBe(['show_assignees' => false, 'show_due' => true, 'show_labels' => true])
            ->and($data['link']['version'])->toBe(1);

        // Shown again (ADR-0017 pattern) and asked again: the same link, no new token.
        expect($this->getJson(pbUrl($this))->assertOk()->json('data.link.url'))->toBe($data['link']['url']);
        expect($this->postJson(pbUrl($this), [], Api::key())->assertOk()->json('data.link.url'))->toBe($data['link']['url']);

        $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('public_board_links')->where('project_id', $this->project['id'])->first());
        expect($row->token_hash)->toBe(hash('sha256', $token))
            ->and(json_encode($row))->not->toContain($token);
        $audit = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'public_board.enabled')->get());
        expect($audit)->toHaveCount(1)->and(json_encode($audit->all()))->not->toContain($token);
    });

    it('refuses a private project and says why; a project made private later loses its link at once', function () {
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $url = Api::url($this->ws, "projects/{$secret['id']}/public-link");
        expect($this->getJson($url)->assertOk()->json('data'))->toMatchArray(['available' => false, 'reason' => 'private', 'link' => null]);
        $this->postJson($url, [], Api::key())->assertStatus(422)->assertJsonPath('code', 'board_link_private_project');

        $token = pbToken(pbEnable($this));
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch($this->project['version']))->assertOk();
        pbPage($this, $token)->assertNotFound();

        // Owner decision (2026-12-02): made private → the link is revoked at once by the system, audited,
        // and does not revive when the project is shared again.
        $this->actingAs(Api::user($this->t['owner']));
        expect($this->getJson(pbUrl($this))->assertOk()->json('data'))->toMatchArray(['available' => false, 'reason' => 'private', 'link' => null]);
        $audit = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'public_board.revoked_private')->first());
        expect($audit)->not->toBeNull()->and($audit->actor_sub)->toBe('system:board-link')->and(json_encode($audit))->not->toContain($token);
        $version = (int) $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->json('data.version');
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'workspace'], Api::ifMatch($version))->assertOk();
        pbPage($this, $token)->assertNotFound();
        $this->actingAs(Api::user($this->t['owner']));
        expect($this->getJson(pbUrl($this))->assertOk()->json('data'))->toMatchArray(['available' => true, 'link' => null]);
    });

    it('keeps a link dormant while the workspace switch or an archive stops it — shown to its admin, can be turned off, back after restore', function () {
        $token = pbToken(pbEnable($this));
        $settings = Api::url($this->ws, 'public-board-settings');
        $this->patchJson($settings, ['enabled' => false])->assertOk();
        $state = $this->getJson(pbUrl($this))->assertOk()->json('data');
        expect($state)->toMatchArray(['available' => false, 'reason' => 'workspace_disabled'])
            ->and($state['link']['dormant'])->toBeTrue()->and($state['link']['url'])->toEndWith("/b/{$token}");
        $this->postJson(pbUrl($this, '/regenerate'), [], Api::key())->assertStatus(422)->assertJsonPath('code', 'board_link_disabled');
        $this->patchJson($settings, ['enabled' => true])->assertOk();

        $undo = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/archive"))->assertOk()->json('undo_token');
        expect($this->getJson(pbUrl($this))->json('data.link.dormant'))->toBeTrue();
        pbPage($this, $token)->assertNotFound();
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        pbPage($this, $token)->assertOk();

        $this->actingAs(Api::user($this->t['owner']));
        $this->patchJson($settings, ['enabled' => false])->assertOk();
        $this->deleteJson(pbUrl($this))->assertOk()->assertJsonPath('data.link', null);
        $this->patchJson($settings, ['enabled' => true])->assertOk();
        pbPage($this, $token)->assertNotFound();
    });

    it('makes no link for an archived project (it could not open) and says why', function () {
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/archive"))->assertOk();
        expect($this->getJson(pbUrl($this))->assertOk()->json('data'))->toMatchArray(['available' => false, 'reason' => 'archived', 'link' => null]);
        $this->postJson(pbUrl($this), [], Api::key())->assertStatus(422)->assertJsonPath('code', 'board_link_archived');
    });

    it('follows the workspace admin switch: off → no new link, every existing one 404; on again → it works', function () {
        $token = pbToken(pbEnable($this));
        $settings = Api::url($this->ws, 'public-board-settings');
        expect($this->getJson($settings)->assertOk()->json('data'))->toBe(['enabled' => true, 'can_manage' => true]);

        $this->patchJson($settings, ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        expect($this->getJson(pbUrl($this))->json('data'))->toMatchArray(['available' => false, 'reason' => 'workspace_disabled']);
        pbPage($this, $token)->assertNotFound();
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson(pbUrl($this, '/regenerate'), [], Api::key())->assertStatus(422)->assertJsonPath('code', 'board_link_disabled');

        $this->patchJson($settings, ['enabled' => true])->assertOk();
        pbPage($this, $token)->assertOk();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'workspace.public_boards_changed')->count()))->toBe(2);
    });

    it('lets only owners and admins flip the workspace switch; members read it, guests do not', function () {
        $settings = Api::url($this->ws, 'public-board-settings');
        $this->actingAs(Api::user($this->t['member']));
        expect($this->getJson($settings)->assertOk()->json('data'))->toBe(['enabled' => true, 'can_manage' => false]);
        $this->patchJson($settings, ['enabled' => false])->assertForbidden();
        $this->actingAs(Api::user($this->t['guest']));
        $this->getJson($settings)->assertNotFound();
        $this->actingAs(Api::user($this->t['admin']));
        $this->patchJson($settings, ['enabled' => false])->assertOk();
        $this->patchJson($settings, ['enabled' => 'nope'])->assertStatus(422);
    });

    it('regenerates: the old link is 404 at once, the new one works; Undo brings the old one back', function () {
        $old = pbToken(pbEnable($this));
        $res = $this->postJson(pbUrl($this, '/regenerate'), [], Api::key())->assertOk();
        $new = pbToken($res->json('data'));
        expect($new)->not->toBe($old)->and($res->json('undo_token'))->toBeString();

        pbPage($this, $old)->assertNotFound();
        $this->get("/b/{$new}")->assertOk();

        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson('/api/v1/undo/'.$res->json('undo_token'))->assertOk();
        expect($this->getJson(pbUrl($this))->json('data.link.url'))->toEndWith("/b/{$old}");
        pbPage($this, $new)->assertNotFound();
        $this->get("/b/{$old}")->assertOk();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->whereIn('action', ['public_board.regenerated', 'public_board.restored'])->count()))->toBe(2);
    });

    it('turns off without a confirmation (rule 4): 404 at once, and Undo turns it back on with the same link', function () {
        $token = pbToken(pbEnable($this));
        $res = $this->deleteJson(pbUrl($this))->assertOk();
        expect($res->json('data.link'))->toBeNull()->and($res->json('undo_token'))->toBeString();
        pbPage($this, $token)->assertNotFound();

        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson('/api/v1/undo/'.$res->json('undo_token'))->assertOk();
        pbPage($this, $token)->assertOk();
        $this->actingAs(Api::user($this->t['owner']));
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'public_board.disabled')->count()))->toBe(1);
        $this->deleteJson(pbUrl($this))->assertOk();
        $this->deleteJson(pbUrl($this))->assertNotFound();
    });

    it('changes the options with If-Match: 428 without it, 409 with the current state when stale', function () {
        pbEnable($this);
        $this->patchJson(pbUrl($this), ['show_assignees' => true])->assertStatus(428);
        $res = $this->patchJson(pbUrl($this), ['show_assignees' => true, 'show_due' => false], Api::ifMatch(1))->assertOk();
        expect($res->json('data.link.options'))->toBe(['show_assignees' => true, 'show_due' => false, 'show_labels' => true])
            ->and($res->json('data.link.version'))->toBe(2);
        $this->patchJson(pbUrl($this), ['show_labels' => false], Api::ifMatch(1))->assertStatus(409)->assertJsonPath('current.link.version', 2);
        $this->patchJson(pbUrl($this), ['show_labels' => 'yes'], Api::ifMatch(2))->assertStatus(422);
    });

    it('checks the right again on Undo: a project admin demoted to editor cannot undo their regenerate (403)', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'admin');
        $this->actingAs(Api::user($this->t['member']));
        $old = pbToken($this->postJson(pbUrl($this), [], Api::key())->assertCreated()->json('data'));
        $undo = $this->postJson(pbUrl($this, '/regenerate'), [], Api::key())->assertOk()->json('undo_token');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->update(['role' => 'editor']));

        $this->postJson("/api/v1/undo/{$undo}")->assertForbidden();
        pbPage($this, $old)->assertNotFound();
    });

    it('is the project admin\'s: an editor sees the project but is refused (403)', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(pbUrl($this))->assertForbidden();
        $this->postJson(pbUrl($this), [], Api::key())->assertForbidden();
    });

    it('creates no new link when the plan does not include it (rule 10); an existing one stays', function () {
        $token = pbToken(pbEnable($this));
        config(['venttask.default_entitlements' => [...(array) config('venttask.default_entitlements'), 'public_board_links.enabled' => false]]);
        $this->postJson(pbUrl($this, '/regenerate'), [], Api::key())->assertStatus(402)->assertJsonPath('code', 'board_link_not_in_plan');
        pbPage($this, $token)->assertOk();
    });
});

describe('the public page — dev notes 4–5', function () {
    it('shows sections, titles, done state and the chosen fields only; outside the app, no cookie, not cached or indexed, no referrer', function () {
        $label = $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'i18n', 'color' => 'mail'], Api::key())->json('data');
        $task = pbTask($this, 'Translate landing to DE, RU, ES', ['due_on' => '2031-03-14', 'assignee_sub' => $this->t['member'], 'description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Inner description']]]]]]);
        $this->putJson(Api::url($this->ws, "tasks/{$task['id']}/labels"), ['label_ids' => [$label['id']]], Api::ifMatch($task['version']))->assertOk();
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Secret comment']]]]]], Api::key())->assertCreated();
        $done = pbTask($this, 'Wireframes');
        $this->patchJson(Api::url($this->ws, "tasks/{$done['id']}"), ['completed' => true], Api::ifMatch($done['version']))->assertOk();
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'A subtask', 'parent_id' => $task['id']], Api::key())->assertCreated();
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'My private task'], Api::key())->assertCreated();
        $token = pbToken(pbEnable($this));

        $page = pbPage($this, $token)->assertOk();
        $html = (string) $page->getContent();
        $page->assertSee('Website relaunch')->assertSee('Alpha')->assertSee($this->sections[0]['name'])
            ->assertSee('Translate landing to DE, RU, ES')->assertSee('Wireframes')->assertSee('i18n')->assertSee('2031-03-14')
            ->assertSee('Made with')->assertSee('Read-only');
        expect($html)->not->toContain('Inner description')->not->toContain('Secret comment')->not->toContain('A subtask')->not->toContain('My private task')
            ->not->toContain($task['id'])->not->toContain($this->project['id'])->not->toContain($this->ws['id'])
            ->not->toContain($this->t['member'])->not->toContain('@example.test')->not->toContain('Anna')->not->toContain('>AK<')
            ->not->toContain($token)->not->toContain('/build/assets/app-');
        expect(substr_count($html, 'data-done'))->toBe(1);
        $page->assertHeader('Referrer-Policy', 'no-referrer');
        expect($page->headers->get('Cache-Control'))->toContain('no-store')
            ->and($page->headers->get('X-Robots-Tag'))->toContain('noindex')
            ->and($page->headers->getCookies())->toBe([]);

        // Assignees on: initials only; due dates and labels off: gone.
        $this->actingAs(Api::user($this->t['owner']));
        $this->patchJson(pbUrl($this), ['show_assignees' => true, 'show_due' => false, 'show_labels' => false], Api::ifMatch(1))->assertOk();
        $html = (string) pbPage($this, $token)->assertOk()->getContent();
        expect($html)->toContain('>AK<')->not->toContain('Anna')->not->toContain('Kovács')->not->toContain('2031-03-14')->not->toContain('>i18n<');
    });

    it('shows nothing of a neighbouring project, private or not, in the same workspace', function () {
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret plans', 'visibility' => 'private'], Api::key())->json('data');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Acquisition shortlist', 'project_id' => $secret['id']], Api::key())->assertCreated();
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other open project'], Api::key())->json('data');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Unrelated open task', 'project_id' => $other['id']], Api::key())->assertCreated();
        pbTask($this, 'Our own task');
        $html = (string) pbPage($this, pbToken(pbEnable($this)))->assertOk()->getContent();

        expect($html)->toContain('Our own task')->not->toContain('Acquisition shortlist')->not->toContain('Secret plans')
            ->not->toContain('Unrelated open task')->not->toContain('Other open project');
    });

    it('marks a timed due date for the reader\'s own zone and keeps an all-day one as its date — in any server zone', function () {
        foreach (['Europe/Budapest', 'UTC', 'America/Mexico_City'] as $zone) {
            config(['app.timezone' => $zone]);
            date_default_timezone_set($zone);
            $this->actingAs(Api::user($this->t['owner']));
            $this->deleteJson(pbUrl($this));
            pbTask($this, "Timed {$zone}", ['due_at' => '2026-12-04T23:30:00Z']);
            pbTask($this, "All day {$zone}", ['due_on' => '2026-12-04']);
            $this->actingAs(Api::user($this->t['owner']));
            $html = (string) pbPage($this, pbToken($this->postJson(pbUrl($this), [], Api::key())->assertSuccessful()->json('data')))->assertOk()->getContent();
            expect($html)->toMatch('#<time datetime="2026-12-04T23:30:00\\+00:00"\\s+data-timed\\s*>#')
                ->toMatch('#<time datetime="2026-12-04"\\s*>Dec 4</time>#');
        }
        date_default_timezone_set('UTC');
    });

    it('reads the board in a fixed number of queries, whatever the number of tasks (no N+1)', function () {
        $label = $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'ops', 'color' => 'sso'], Api::key())->json('data');
        $queries = function (int $tasks) use ($label): int {
            $this->actingAs(Api::user($this->t['owner']));
            for ($i = 0; $i < $tasks; $i++) {
                $task = pbTask($this, "Task {$i}", ['assignee_sub' => $this->t['member']]);
                $this->putJson(Api::url($this->ws, "tasks/{$task['id']}/labels"), ['label_ids' => [$label['id']]], Api::ifMatch($task['version']))->assertOk();
            }
            $this->actingAs(Api::user($this->t['owner']));
            $live = $this->getJson(pbUrl($this))->json('data.link');
            $token = $live === null ? pbToken(pbEnable($this)) : pbToken(['link' => $live]);
            $version = (int) $this->getJson(pbUrl($this))->json('data.link.version');
            $this->patchJson(pbUrl($this), ['show_assignees' => true], Api::ifMatch($version))->assertOk();
            auth()->logout();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get("/b/{$token}")->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $few = $queries(2);
        expect($queries(20))->toBe($few);
    });

    it('speaks the browser\'s language (or ?lang=)', function () {
        $token = pbToken(pbEnable($this));
        auth()->logout();
        $this->withHeader('Accept-Language', 'hu-HU,hu;q=0.9')->get("/b/{$token}")->assertOk()->assertHeader('Content-Language', 'hu')->assertSee('Csak olvasható');
        $this->get("/b/{$token}?lang=de")->assertOk()->assertHeader('Content-Language', 'de');
    });

    it('answers every failure with one and the same 404 page — unknown, malformed, regenerated, revoked, private, archived, trashed, admin-disabled, deleted workspace (no enumeration)', function () {
        $settings = Api::url($this->ws, 'public-board-settings');
        $bodies = [];
        $check = function (string $token) use (&$bodies): void {
            $res = pbPage($this, $token)->assertNotFound();
            $res->assertHeader('Referrer-Policy', 'no-referrer');
            expect($res->headers->get('X-Robots-Tag'))->toContain('noindex')->and($res->headers->get('Cache-Control'))->toContain('no-store');
            $bodies[] = (string) $res->getContent();
            $this->actingAs(Api::user($this->t['owner']));
        };
        $check(str_repeat('x', 43));
        $check('short');

        $old = pbToken(pbEnable($this));
        $this->postJson(pbUrl($this, '/regenerate'), [], Api::key())->assertOk();
        $check($old);
        $token = pbToken($this->getJson(pbUrl($this))->json('data'));

        $undo = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/archive"))->assertOk()->json('undo_token');
        $check($token);
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        pbPage($this, $token)->assertOk();
        $this->actingAs(Api::user($this->t['owner']));

        $this->deleteJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertOk();
        $check($token);
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/restore"), [], Api::key())->assertOk();
        pbPage($this, $token)->assertOk();
        $this->actingAs(Api::user($this->t['owner']));

        $this->patchJson($settings, ['enabled' => false])->assertOk();
        $check($token);
        $this->patchJson($settings, ['enabled' => true])->assertOk();

        $this->deleteJson(pbUrl($this))->assertOk();
        $check($token);

        expect(array_unique($bodies))->toHaveCount(1);
        expect($bodies[0])->toContain('This link isn’t available')->not->toContain('Website relaunch')->not->toContain('Alpha');
    });

    it('dies with its workspace', function () {
        $token = pbToken(pbEnable($this));
        $this->postJson(Api::url($this->ws, 'deletion'), ['name' => 'Alpha'], Api::key())->assertOk();
        pbPage($this, $token)->assertNotFound();
    });

    it('throttles page loads per address — every token tried counts (60 / minute)', function () {
        $token = pbToken(pbEnable($this));
        auth()->logout();
        for ($i = 0; $i < 59; $i++) {
            $this->get('/b/'.str_repeat('y', 43))->assertNotFound();
        }
        $this->get("/b/{$token}")->assertOk();
        $this->get("/b/{$token}")->assertStatus(429);
    });

    it('never writes the token into a log line', function () {
        expect(RedactSecretPaths::redact('GET /b/'.str_repeat('Q', 43).' failed'))->toBe('GET /b/[redacted] failed');
    });
});
