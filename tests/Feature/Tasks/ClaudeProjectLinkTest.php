<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Tasks\Application\Actions\ForgetErasedClaudeLinks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M7.14 — a Claude (Team) project linked to a ventTask project or task (Figma 167:26650 + dev notes;
 * owner decision: link only — no status, no API call, no AI). One link per project / per task; editors
 * and up link, edit and unlink (with an Undo, rule 4); everyone who sees the subject sees the chip.
 * Only https://claude.ai/project/<uuid> is accepted. Saving never reaches out to Claude.
 */
const CPL_UUID = '0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10';
const CPL_URL = 'https://claude.ai/project/'.CPL_UUID;

beforeEach(function () {
    Http::preventStrayRequests(); // dev note 2: saving makes no outbound call
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = (string) $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'visibility' => 'private'], Api::key())->assertCreated()->json('data.id');
    $this->task = (string) $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Translate landing', 'project_id' => $this->project], Api::key())->assertCreated()->json('data.id');
    Api::addToProject($this->ws, $this->t['owner'], $this->project, $this->t['member'], 'editor');
    Api::addToProject($this->ws, $this->t['owner'], $this->project, $this->t['member2'], 'viewer');
});

function cplPath(object $test, string $type = 'project', ?string $id = null): string
{
    $id ??= $type === 'project' ? $test->project : $test->task;

    return Api::url($test->ws, ($type === 'project' ? 'projects/' : 'tasks/').$id.'/claude-link');
}

function cplLink(object $test, string $type = 'project', array $body = ['url' => CPL_URL, 'label' => 'Launch research'], ?string $as = null, ?string $id = null): TestResponse
{
    $test->actingAs(Api::user($as ?? $test->t['member']));

    return $test->putJson(cplPath($test, $type, $id), $body);
}

describe('linking (dev notes 1, 2)', function () {
    it('links a Claude project to a project and to a task, and shows it to everyone who sees them', function (string $type) {
        cplLink($this, $type)->assertCreated()
            ->assertJsonPath('data.url', CPL_URL)
            ->assertJsonPath('data.label', 'Launch research')
            ->assertJsonPath('data.subject_type', $type)
            ->assertJsonPath('meta.can_edit', true);

        $this->actingAs(Api::user($this->t['member2']));
        $this->getJson(cplPath($this, $type))->assertOk()
            ->assertJsonPath('data.url', CPL_URL)
            ->assertJsonPath('data.label', 'Launch research')
            ->assertJsonPath('meta.can_edit', false)
            ->assertJsonMissingPath('data.created_by');
        Http::assertNothingSent();
    })->with(['project', 'task']);

    it('answers an empty link with null, and tells an editor they may link', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(cplPath($this))->assertOk()->assertJsonPath('data', null)->assertJsonPath('meta.can_edit', true);
    });

    it('keeps one link per subject: linking again edits it (Edit link…)', function () {
        cplLink($this)->assertCreated();
        cplLink($this, body: ['url' => 'https://claude.ai/project/11111111-2222-4333-8444-555555555555', 'label' => null])->assertOk()
            ->assertJsonPath('data.label', null);
        $rows = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('claude_project_links')->where('project_id', $this->project)->get());
        expect($rows)->toHaveCount(1)->and($rows[0]->url)->toBe('https://claude.ai/project/11111111-2222-4333-8444-555555555555');
    });

    it('keeps a project link and a task link apart', function () {
        cplLink($this, 'project')->assertCreated();
        cplLink($this, 'task', ['url' => 'https://claude.ai/project/11111111-2222-4333-8444-555555555555'])->assertCreated();
        $this->getJson(cplPath($this, 'project'))->assertJsonPath('data.url', CPL_URL);
        $this->getJson(cplPath($this, 'task'))->assertJsonPath('data.url', 'https://claude.ai/project/11111111-2222-4333-8444-555555555555');
    });

    it('caps the label at 120 characters and refuses control characters', function () {
        cplLink($this, body: ['url' => CPL_URL, 'label' => str_repeat('é', 120)])->assertCreated();
        cplLink($this, body: ['url' => CPL_URL, 'label' => str_repeat('a', 121)])->assertUnprocessable()->assertJsonValidationErrors('label');
        cplLink($this, body: ['url' => CPL_URL, 'label' => "Launch\u{0007}research"])->assertUnprocessable()->assertJsonValidationErrors('label');
        cplLink($this, body: ['url' => CPL_URL, 'label' => ['x']])->assertUnprocessable()->assertJsonValidationErrors('label');
    });

    it('refuses bidi, invisible and tag characters in the label, but keeps emoji sequences (ZWJ)', function (string $label) {
        cplLink($this, body: ['url' => CPL_URL, 'label' => $label])->assertUnprocessable()
            ->assertJsonValidationErrors('label')->assertJsonPath('errors.label.0', 'errors.claude_project_label');
    })->with([
        'right-to-left override' => "Launch\u{202E}hcraeser",
        'right-to-left isolate' => "Launch \u{2067}research\u{2069}",
        'left-to-right mark' => "Launch\u{200E}research",
        'Arabic letter mark' => "Launch\u{061C}research",
        'zero-width space' => "Launch\u{200B}research",
        'word joiner' => "Launch\u{2060}research",
        'BOM inside (Laravel trims one at the edge)' => "Launch\u{FEFF}research",
        'tag character' => "Launch research\u{E0041}\u{E007F}",
        'line separator' => "Launch\u{2028}research",
    ]);

    it('takes a label with an emoji ZWJ sequence', function () {
        cplLink($this, body: ['url' => CPL_URL, 'label' => "Team \u{1F469}\u{200D}\u{1F4BB} research"])->assertCreated()->assertJsonPath('data.label', "Team \u{1F469}\u{200D}\u{1F4BB} research");
    });

    it('saves the same link again without a second audit row (idempotent PUT)', function () {
        cplLink($this)->assertCreated();
        cplLink($this)->assertOk()->assertJsonPath('data.label', 'Launch research');
        $actions = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'like', 'claude_link.%')->pluck('action')->all());
        expect($actions)->toBe(['claude_link.linked']);
    });

    it('audits link, edit, unlink and restore — ids only, never the label', function () {
        cplLink($this)->assertCreated();
        cplLink($this, body: ['url' => CPL_URL, 'label' => 'Renamed'])->assertOk();
        $token = $this->deleteJson(cplPath($this))->assertOk()->json('undo_token');
        $this->postJson('/api/v1/undo/'.$token)->assertSuccessful();

        $audit = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'like', 'claude_link.%')->orderBy('id')->get());
        expect($audit->pluck('action')->all())->toBe(['claude_link.linked', 'claude_link.updated', 'claude_link.unlinked', 'claude_link.restored'])
            ->and($audit->pluck('actor_sub')->unique()->all())->toBe([$this->t['member']])
            ->and($audit->pluck('subject_type')->unique()->all())->toBe(['project']);
        expect(json_encode($audit->all()))->not->toContain('Launch research')->not->toContain('Renamed');
    });
});

describe('the URL (dev note 2: ^https://claude.ai/project/<uuid>$, 422 otherwise)', function () {
    it('refuses everything but a claude.ai project address', function (string $url) {
        cplLink($this, body: ['url' => $url, 'label' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('url');
        Http::assertNothingSent();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('claude_project_links')->count()))->toBe(0);
    })->with([
        'plain http' => 'http://claude.ai/project/'.CPL_UUID,
        'another host' => 'https://example.com/project/123',
        'lookalike suffix' => 'https://claude.ai.evil.example/project/'.CPL_UUID,
        'lookalike prefix' => 'https://evilclaude.ai/project/'.CPL_UUID,
        'subdomain' => 'https://www.claude.ai/project/'.CPL_UUID,
        'userinfo pointing elsewhere' => 'https://claude.ai@evil.example/project/'.CPL_UUID,
        'userinfo' => 'https://user:pass@claude.ai/project/'.CPL_UUID,
        'port' => 'https://claude.ai:443/project/'.CPL_UUID,
        'IDN lookalike (Cyrillic e)' => 'https://claudе.ai/project/'.CPL_UUID,
        'punycode' => 'https://xn--claud-0nf.ai/project/'.CPL_UUID,
        'upper-case host' => 'https://CLAUDE.AI/project/'.CPL_UUID,
        'trailing slash' => 'https://claude.ai/project/'.CPL_UUID.'/',
        'query' => 'https://claude.ai/project/'.CPL_UUID.'?ref=x',
        'fragment' => 'https://claude.ai/project/'.CPL_UUID.'#x',
        'trailing newline inside' => 'https://claude.ai/project/'.CPL_UUID."\nx",
        'encoded newline' => 'https://claude.ai/project/'.CPL_UUID.'%0a',
        'not a uuid' => 'https://claude.ai/project/not-a-uuid',
        'uuid too short' => 'https://claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f1',
        'dashes only' => 'https://claude.ai/project/------------------------------------',
        'upper-case uuid' => 'https://claude.ai/project/'.strtoupper(CPL_UUID),
        'a chat, not a project' => 'https://claude.ai/chat/'.CPL_UUID,
        'path traversal' => 'https://claude.ai/project/../project/'.CPL_UUID,
        'double slash' => 'https://claude.ai//project/'.CPL_UUID,
        'backslashes' => 'https:\\\\claude.ai\\project\\'.CPL_UUID,
        'protocol-relative' => '//claude.ai/project/'.CPL_UUID,
        'javascript' => 'javascript:alert(1)//claude.ai/project/'.CPL_UUID,
        'data' => 'data:text/html,https://claude.ai/project/'.CPL_UUID,
        'empty' => '',
    ]);

    it('refuses a URL that is not a string', function () {
        cplLink($this, body: ['url' => [CPL_URL]])->assertUnprocessable()->assertJsonValidationErrors('url');
        cplLink($this, body: ['label' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('url');
    });

    it('takes the address with surrounding spaces trimmed', function () {
        cplLink($this, body: ['url' => '  '.CPL_URL.'  '])->assertCreated()->assertJsonPath('data.url', CPL_URL);
    });
});

describe('who may link (dev note 4, rules 2 and 4)', function () {
    it('lets editors and admins link, edit and unlink; commenters and viewers only see the chip', function () {
        cplLink($this, as: $this->t['owner'])->assertCreated();
        Api::addToProject($this->ws, $this->t['owner'], $this->project, $this->t['admin'], 'commenter'); // a workspace admin is project admin anyway
        foreach (['member2'] as $readOnly) {
            cplLink($this, as: $this->t[$readOnly])->assertForbidden();
            cplLink($this, 'task', as: $this->t[$readOnly])->assertForbidden();
            $this->deleteJson(cplPath($this))->assertForbidden();
            $this->getJson(cplPath($this))->assertOk()->assertJsonPath('meta.can_edit', false);
        }
        cplLink($this, as: $this->t['admin'])->assertOk();
    });

    it('answers 404 to someone who cannot see a private project or task — before any validation', function () {
        $this->actingAs(Api::user($this->t['guest']));
        foreach (['project', 'task'] as $type) {
            $this->getJson(cplPath($this, $type))->assertNotFound();
            $this->putJson(cplPath($this, $type), ['url' => 'nonsense'])->assertNotFound();
            $this->deleteJson(cplPath($this, $type))->assertNotFound();
        }
    });

    it('keeps a private task (no project) to its creator: others get 404, even workspace owners', function () {
        $this->actingAs(Api::user($this->t['member']));
        $private = (string) $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'My private thing'], Api::key())->assertCreated()->json('data.id');
        cplLink($this, 'task', id: $private)->assertCreated();
        foreach (['owner', 'admin', 'member2'] as $who) {
            $this->actingAs(Api::user($this->t[$who]));
            $this->getJson(cplPath($this, 'task', $private))->assertNotFound();
            $this->deleteJson(cplPath($this, 'task', $private))->assertNotFound();
        }
    });

    it('makes an archived project read-only', function () {
        cplLink($this)->assertCreated();
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson(Api::url($this->ws, "projects/{$this->project}/archive"))->assertSuccessful();
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(cplPath($this))->assertOk()->assertJsonPath('meta.can_edit', false);
        cplLink($this)->assertForbidden();
        $this->deleteJson(cplPath($this))->assertForbidden();
    });

    it('answers 404 for another workspace\'s project or task, and does not touch its link', function () {
        $u = Tenancy::sub();
        Tenancy::profile($u);
        $b = Tenancy::workspace('Bravo', [$u => 'owner']);
        $this->actingAs(Api::user($u));
        $bProject = (string) $this->postJson(Api::url($b, 'projects'), ['name' => 'Bravo'], Api::key())->assertCreated()->json('data.id');
        $this->putJson(Api::url($b, "projects/{$bProject}/claude-link"), ['url' => CPL_URL])->assertCreated();

        $this->actingAs(Api::user($this->t['owner']));
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->json($method, Api::url($this->ws, "projects/{$bProject}/claude-link"), ['url' => CPL_URL])->assertNotFound();
            $this->json($method, Api::url($b, "projects/{$bProject}/claude-link"), ['url' => CPL_URL])->assertNotFound();
        }
        $this->actingAs(Api::user($u));
        $this->getJson(Api::url($b, "projects/{$bProject}/claude-link"))->assertOk()->assertJsonPath('data.url', CPL_URL);
    });
});

describe('unlink with an Undo (dev note 3, rule 4: no confirmation dialog)', function () {
    it('unlinks at once and brings the same link back on Undo', function () {
        cplLink($this, 'task')->assertCreated();
        $token = $this->deleteJson(cplPath($this, 'task'))->assertOk()->assertJsonStructure(['undo_token', 'undo_expires_at'])->json('undo_token');
        $this->getJson(cplPath($this, 'task'))->assertJsonPath('data', null);

        $this->postJson('/api/v1/undo/'.$token)->assertSuccessful();
        $this->getJson(cplPath($this, 'task'))->assertJsonPath('data.url', CPL_URL)->assertJsonPath('data.label', 'Launch research');
    });

    it('answers 404 when there is nothing to unlink', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->deleteJson(cplPath($this))->assertNotFound();
    });

    it('does not overwrite a link made after the unlink', function () {
        cplLink($this)->assertCreated();
        $token = $this->deleteJson(cplPath($this))->json('undo_token');
        cplLink($this, body: ['url' => 'https://claude.ai/project/11111111-2222-4333-8444-555555555555', 'label' => 'Newer'])->assertCreated();
        $this->postJson('/api/v1/undo/'.$token)->assertSuccessful();
        $this->getJson(cplPath($this))->assertJsonPath('data.label', 'Newer');
    });

    it('does not undo for someone who lost the edit right meanwhile', function () {
        cplLink($this)->assertCreated();
        $token = $this->deleteJson(cplPath($this))->json('undo_token');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project)->where('sub', $this->t['member'])->update(['role' => 'viewer']));
        expect($this->postJson('/api/v1/undo/'.$token)->status())->toBeGreaterThanOrEqual(400);
        $this->getJson(cplPath($this))->assertJsonPath('data', null);
    });
});

describe('lifecycle', function () {
    it('goes with the task when it is deleted for good', function () {
        cplLink($this, 'task')->assertCreated();
        cplLink($this, 'project')->assertCreated();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $this->task)->delete());
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('claude_project_links')->where('task_id', $this->task)->count()))->toBe(0)
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('claude_project_links')->where('project_id', $this->project)->count()))->toBe(1);
    });

    it('forgets who linked it when the account is erased (spec 18); the link stays with the workspace', function () {
        cplLink($this)->assertCreated();
        expect(collect(Event::getRawListeners()[AccountErased::class] ?? [])->contains(fn ($l) => $l === [ForgetErasedClaudeLinks::class, 'handle']))->toBeTrue();
        // The listener works on the owner connection across workspaces; here it shares the test's
        // connection (and transaction), inside the workspace's scope, so it sees the row written above.
        DB::purge('pgsql_owner');
        app('db')->extend('pgsql_owner', fn () => DB::connection('pgsql'));
        Api::inScope($this->ws, $this->t['owner'], fn () => app(ForgetErasedClaudeLinks::class)->handle(new AccountErased($this->t['member'], null, null)));
        $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('claude_project_links')->where('project_id', $this->project)->first());
        expect($row)->not->toBeNull()->and($row->created_by)->toBeNull()->and($row->url)->toBe(CPL_URL);
    });
});
