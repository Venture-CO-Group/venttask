<?php

declare(strict_types=1);

use App\Modules\Collaboration\Application\Actions\PurgeDeletedDocs;
use App\Modules\Notifications\Application\Queries\Inbox;
use App\Modules\Notifications\Application\Queries\NotificationSettings;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.13 (owner decisions 2026-12-01, H57 (4) and (7)):
 * - an @-mention in a project doc tells the person — only a newly added one (against the page's
 *   previous version), only who may see the project (rule 2), in the "Mentioned" group, once per save;
 *   the line opens the doc;
 * - deleted pages wait in the project's doc trash for 30 days (editors and up see and restore them,
 *   as they may delete them); a restore brings the subpages deleted with the page; a daily job
 *   removes what was deleted more than 30 days ago, with its versions.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'template' => 'kanban'], Api::key())->json('data');
});

/** @param  list<string>  $mentions */
function dtBody(string $text, array $mentions = []): array
{
    $content = [['type' => 'text', 'text' => $text]];
    foreach ($mentions as $sub) {
        $content[] = ['type' => 'mention', 'attrs' => ['id' => $sub, 'label' => 'Someone']];
    }

    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $content]]];
}

function dtCreate(object $test, string $title, ?string $parent = null, ?string $project = null): array
{
    return $test->postJson(Api::url($test->ws, 'projects/'.($project ?? $test->project['id']).'/docs'), array_filter(['title' => $title, 'parent_id' => $parent]), Api::key())->assertCreated()->json('data');
}

function dtSave(object $test, string $doc, int $version, array $changes): TestResponse
{
    return $test->patchJson(Api::url($test->ws, "docs/{$doc}"), $changes, Api::ifMatch($version));
}

function dtInbox(object $test, string $as, ?string $filter = null): array
{
    app(DrainOutbox::class)->handle(500);
    $test->actingAs(Api::user($as));

    return $test->getJson('/api/v1/me/inbox'.($filter ? "?filter={$filter}" : ''))->assertOk()->json('items');
}

function dtTrash(object $test, ?string $project = null): TestResponse
{
    return $test->getJson(Api::url($test->ws, 'projects/'.($project ?? $test->project['id']).'/docs/trash'));
}

describe('doc mentions — H57 (4)', function () {
    it('tells a newly mentioned person once, as a mention that opens the doc', function () {
        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['member2'], 'viewer');
        $doc = dtCreate($this, 'Copy guidelines');
        dtSave($this, $doc['id'], 1, ['body' => dtBody('Please check ', [$this->t['member2']])])->assertOk();

        $mine = dtInbox($this, $this->t['member2']);
        expect(array_column($mine, 'kind'))->toBe(['doc_mentioned'])
            ->and($mine[0]['project']['id'])->toBe($this->project['id'])
            ->and($mine[0]['doc'])->toBe('Copy guidelines')
            ->and($mine[0]['link'])->toBe("/w/{$this->ws['slug']}/p/{$this->project['id']}/docs?doc={$doc['id']}")
            ->and($mine[0]['actor']['sub'])->toBe($this->t['member']);
        // The "Mentioned" filter and settings group, like the other mentions.
        expect(array_column(dtInbox($this, $this->t['member2'], 'mentions'), 'kind'))->toBe(['doc_mentioned'])
            ->and(NotificationSettings::KIND_GROUP['doc_mentioned'])->toBe('mentioned')
            ->and(Inbox::KINDS['mentions'])->toContain('doc_mentioned');

        // Saved again with the same mention (other words): nobody is told again.
        $this->actingAs(Api::user($this->t['member']));
        dtSave($this, $doc['id'], 2, ['body' => dtBody('Please check this week ', [$this->t['member2']])])->assertOk();
        dtSave($this, $doc['id'], 3, ['title' => 'Copy rules'])->assertOk();
        expect(dtInbox($this, $this->t['member2']))->toHaveCount(1);
    });

    it('review nit: the excerpt is the words around the mention, not the page\'s opening', function () {
        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['member2'], 'viewer');
        $doc = dtCreate($this, 'Long page');
        $intro = str_repeat('Background and context for the launch. ', 12);
        $body = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $intro]]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Translations: '], ['type' => 'mention', 'attrs' => ['id' => $this->t['member2'], 'label' => 'Bea']], ['type' => 'text', 'text' => ' please review the German copy by Friday.']]],
        ]];
        dtSave($this, $doc['id'], 1, ['body' => $body])->assertOk();

        $excerpt = dtInbox($this, $this->t['member2'])[0]['excerpt'];
        expect($excerpt)->toBe('Translations: @Bea please review the German copy by Friday.');

        // A long block: a window around the mention, marked where it was cut.
        $this->actingAs(Api::user($this->t['member']));
        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['admin'], 'viewer');
        $long = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => $intro], ['type' => 'mention', 'attrs' => ['id' => $this->t['admin'], 'label' => 'Ada']], ['type' => 'text', 'text' => ' owns the sign-off. '.$intro],
        ]]]];
        dtSave($this, $doc['id'], 2, ['body' => $long])->assertOk();
        $cut = dtInbox($this, $this->t['admin'])[0]['excerpt'];
        expect($cut)->toContain('@Ada owns the sign-off')->toStartWith('…')->toEndWith('…')
            ->and(mb_strlen($cut))->toBeLessThanOrEqual(162);
    });

    it('tells only those added since the previous version, never the author', function () {
        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['member2'], 'editor');
        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['admin'], 'viewer');
        $doc = dtCreate($this, 'Plan');
        dtSave($this, $doc['id'], 1, ['body' => dtBody('Hi ', [$this->t['member2'], $this->t['member']])])->assertOk();
        dtSave($this, $doc['id'], 2, ['body' => dtBody('Hi ', [$this->t['member2'], $this->t['admin']])])->assertOk();

        expect(array_column(dtInbox($this, $this->t['member2']), 'kind'))->toBe(['doc_mentioned'])
            ->and(array_column(dtInbox($this, $this->t['admin']), 'kind'))->toBe(['doc_mentioned'])
            ->and(dtInbox($this, $this->t['member']))->toBe([]);
    });

    it('does not tell someone who cannot see the project (rule 2)', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $doc = dtCreate($this, 'Plan', null, $private['id']);
        dtSave($this, $doc['id'], 1, ['body' => dtBody('Hi ', [$this->t['member2']])])->assertOk();

        expect(dtInbox($this, $this->t['member2']))->toBe([]);
    });

    it('restoring an old version or duplicating a page tells nobody', function () {
        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['member2'], 'viewer');
        $doc = dtCreate($this, 'Plan');
        $first = $this->getJson(Api::url($this->ws, "docs/{$doc['id']}/versions"))->json('data.0.id');
        dtSave($this, $doc['id'], 1, ['body' => dtBody('Hi ', [$this->t['member2']])])->assertOk();
        expect(dtInbox($this, $this->t['member2']))->toHaveCount(1);

        $this->actingAs(Api::user($this->t['member']));
        dtSave($this, $doc['id'], 2, ['body' => dtBody('Nobody.')])->assertOk();
        $second = collect($this->getJson(Api::url($this->ws, "docs/{$doc['id']}/versions"))->json('data'))->firstWhere('version', 2)['id'];
        $this->postJson(Api::url($this->ws, "docs/{$doc['id']}/versions/{$second}/restore"), [], Api::ifMatch(3))->assertOk();
        $this->postJson(Api::url($this->ws, "docs/{$doc['id']}/duplicate"), ['title' => 'Copy'], Api::key())->assertCreated();
        expect($first)->not->toBeEmpty()
            ->and(dtInbox($this, $this->t['member2']))->toHaveCount(1);
    });

    it('drops the line once the reader may no longer see the project', function () {
        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['member2'], 'viewer');
        $doc = dtCreate($this, 'Plan');
        dtSave($this, $doc['id'], 1, ['body' => dtBody('Hi ', [$this->t['member2']])])->assertOk();
        expect(dtInbox($this, $this->t['member2']))->toHaveCount(1);

        $this->actingAs(Api::user($this->t['member']));
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch(1))->assertOk();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member2'])->delete());
        expect(dtInbox($this, $this->t['member2']))->toBe([]);
    });
});

describe('doc trash — H57 (7)', function () {
    it('lists deleted pages with who deleted them and when they go; a subpage deleted with its page rides along', function () {
        $plan = dtCreate($this, 'Content plan');
        dtCreate($this, 'DE copy', $plan['id']);
        $brief = dtCreate($this, 'Brief');
        $this->deleteJson(Api::url($this->ws, "docs/{$plan['id']}"))->assertOk();
        $this->travel(2)->days();
        $this->deleteJson(Api::url($this->ws, "docs/{$brief['id']}"))->assertOk();

        $trash = dtTrash($this)->assertOk()->json();
        expect($trash['meta'])->toMatchArray(['retention_days' => 30, 'can_restore' => true])
            // The soonest to go first, as in the workspace trash.
            ->and(array_column($trash['data'], 'title'))->toBe(['Content plan', 'Brief'])
            ->and($trash['data'][0])->toMatchArray(['id' => $plan['id'], 'subpages' => 1, 'parent_id' => null, 'expires_at' => '2026-12-30T10:00:00+00:00', 'deleted_at' => '2026-11-30T10:00:00+00:00'])
            ->and($trash['data'][0]['deleted_by'])->toMatchArray(['sub' => $this->t['member']])
            ->and($trash['data'][1]['subpages'])->toBe(0);
    });

    it('restores a page with the subpages deleted with it, at the end of its level', function () {
        $plan = dtCreate($this, 'Content plan');
        $de = dtCreate($this, 'DE copy', $plan['id']);
        $ru = dtCreate($this, 'RU copy', $plan['id']);
        dtCreate($this, 'Launch');
        $this->deleteJson(Api::url($this->ws, "docs/{$ru['id']}"))->assertOk(); // earlier, on its own
        $this->travel(1)->hours();
        $this->deleteJson(Api::url($this->ws, "docs/{$plan['id']}"))->assertOk();

        $this->postJson(Api::url($this->ws, "docs/{$plan['id']}/restore"))->assertOk()->assertJsonPath('data.id', $plan['id']);
        expect(array_column($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"))->json('data'), 'title'))->toBe(['Launch', 'Content plan', 'DE copy']);
        // The subpage deleted on its own stays in the trash; restored, it goes back under its page.
        expect(array_column(dtTrash($this)->json('data'), 'id'))->toBe([$ru['id']]);
        $this->postJson(Api::url($this->ws, "docs/{$ru['id']}/restore"))->assertOk()->assertJsonPath('data.parent_id', $plan['id']);
        expect(dtTrash($this)->json('data'))->toBe([])
            ->and($de['id'])->not->toBeEmpty();
    });

    it('puts a subpage whose page is still in the trash back at the top level', function () {
        $plan = dtCreate($this, 'Content plan');
        $de = dtCreate($this, 'DE copy', $plan['id']);
        $this->deleteJson(Api::url($this->ws, "docs/{$de['id']}"))->assertOk();
        $this->travel(1)->minutes();
        $this->deleteJson(Api::url($this->ws, "docs/{$plan['id']}"))->assertOk();
        expect(array_column(dtTrash($this)->json('data'), 'title'))->toBe(['DE copy', 'Content plan']);

        $this->postJson(Api::url($this->ws, "docs/{$de['id']}/restore"))->assertOk()->assertJsonPath('data.parent_id', null);
        expect(array_column($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"))->json('data'), 'title'))->toBe(['DE copy']);
    });

    it('review S1: puts a subpage back at the top level when its page has since moved under another page (two levels only)', function () {
        $p = dtCreate($this, 'P');
        $q = dtCreate($this, 'Q');
        $c = dtCreate($this, 'C', $p['id']);
        $this->deleteJson(Api::url($this->ws, "docs/{$c['id']}"))->assertOk();
        // With C in the trash, P has no live subpage: it may move under Q.
        $this->postJson(Api::url($this->ws, "docs/{$p['id']}/move"), ['parent_id' => $q['id'], 'position' => 0])->assertSuccessful();

        $this->postJson(Api::url($this->ws, "docs/{$c['id']}/restore"))->assertOk()->assertJsonPath('data.parent_id', null);
        $tree = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"))->json('data');
        expect(collect($tree)->firstWhere('id', $c['id'])['parent_id'])->toBeNull()
            ->and(collect($tree)->firstWhere('id', $p['id'])['parent_id'])->toBe($q['id']);
    });

    it('refuses a live page and one past 30 days (404); commenters and viewers may not (403)', function () {
        $live = dtCreate($this, 'Live');
        $this->postJson(Api::url($this->ws, "docs/{$live['id']}/restore"))->assertNotFound();
        $old = dtCreate($this, 'Old');
        $this->deleteJson(Api::url($this->ws, "docs/{$old['id']}"))->assertOk();
        $gone = dtCreate($this, 'Kept');
        $this->deleteJson(Api::url($this->ws, "docs/{$gone['id']}"))->assertOk();
        $this->travel(31)->days();
        expect(dtTrash($this)->json('data'))->toBe([]);
        $this->postJson(Api::url($this->ws, "docs/{$old['id']}/restore"))->assertNotFound();

        $fresh = dtCreate($this, 'Fresh');
        $this->deleteJson(Api::url($this->ws, "docs/{$fresh['id']}"))->assertOk();
        foreach (['commenter', 'viewer'] as $role) {
            Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member2'])->delete());
            Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], $role);
            $this->actingAs(Api::user($this->t['member2']));
            dtTrash($this)->assertForbidden();
            $this->postJson(Api::url($this->ws, "docs/{$fresh['id']}/restore"))->assertForbidden();
        }
    });

    it('is private with a private project: 404 to an outsider and to another workspace', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $doc = dtCreate($this, 'Plan', null, $private['id']);
        $this->deleteJson(Api::url($this->ws, "docs/{$doc['id']}"))->assertOk();
        foreach (['member2', 'guest'] as $outsider) {
            $this->actingAs(Api::user($this->t[$outsider]));
            dtTrash($this, $private['id'])->assertNotFound();
            $this->postJson(Api::url($this->ws, "docs/{$doc['id']}/restore"))->assertNotFound();
        }
        $other = Api::team('Bravo');
        $this->actingAs(Api::user($other['owner']));
        $this->postJson(Api::url($other['ws'], "docs/{$doc['id']}/restore"))->assertNotFound();
    });

    it('removes pages deleted more than 30 days ago for good, with their versions and subpages, every day', function () {
        $plan = dtCreate($this, 'Content plan');
        $de = dtCreate($this, 'DE copy', $plan['id']);
        dtSave($this, $de['id'], 1, ['body' => dtBody('Week 1.')])->assertOk();
        $this->deleteJson(Api::url($this->ws, "docs/{$plan['id']}"))->assertOk();
        $this->travel(10)->days();
        $recent = dtCreate($this, 'Recent');
        $this->deleteJson(Api::url($this->ws, "docs/{$recent['id']}"))->assertOk();
        $live = dtCreate($this, 'Live');
        $this->travel(21)->days();

        // (The command finds the workspaces on the owner connection, outside this test's transaction.)
        $this->artisan('docs:purge')->assertSuccessful();
        expect(app(PurgeDeletedDocs::class)->workspace($this->ws['id'], now()->subDays(30)))->toBe(2);
        $rows = fn (string $table, string $column, array $ids): int => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table($table)->whereIn($column, $ids)->count());
        expect($rows('project_docs', 'id', [$plan['id'], $de['id']]))->toBe(0)
            ->and($rows('project_doc_versions', 'doc_id', [$plan['id'], $de['id']]))->toBe(0)
            ->and($rows('project_docs', 'id', [$recent['id'], $live['id']]))->toBe(2)
            ->and(array_column(dtTrash($this)->json('data'), 'title'))->toBe(['Recent']);

        $events = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command);
        expect($events->contains(fn (string $c) => str_contains($c, 'docs:purge')))->toBeTrue();
    });
});
