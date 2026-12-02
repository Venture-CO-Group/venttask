<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.6 E2 — project docs / wiki (spec 23.6, Figma 144:23628 + dev notes): a page tree per project
 * two levels deep, Tiptap with headings and embedded task cards, last editor and time, the last 50
 * versions with restore (Undo), save with If-Match (409 with the current page), delete with Undo,
 * private with a private project (rules 1, 2).
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'template' => 'kanban'], Api::key())->json('data');
});

function pdBody(string $text, ?string $heading = null): array
{
    $content = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]];
    if ($heading !== null) {
        array_unshift($content, ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => $heading]]]);
    }

    return ['type' => 'doc', 'content' => $content];
}

function pdCreate(object $test, string $title, ?string $parent = null, ?string $project = null): TestResponse
{
    return $test->postJson(Api::url($test->ws, 'projects/'.($project ?? $test->project['id']).'/docs'), array_filter(['title' => $title, 'parent_id' => $parent]), Api::key());
}

function pdSave(object $test, string $doc, int $version, array $changes): TestResponse
{
    return $test->patchJson(Api::url($test->ws, "docs/{$doc}"), $changes, Api::ifMatch($version));
}

function pdTree(object $test, ?string $project = null): array
{
    return $test->getJson(Api::url($test->ws, 'projects/'.($project ?? $test->project['id']).'/docs'))->assertOk()->json();
}

describe('pages — E2', function () {
    it('builds a two-level tree in order; a third level is refused (422)', function () {
        $brief = pdCreate($this, 'Project brief')->assertCreated()->json('data');
        $copy = pdCreate($this, 'Copy guidelines')->assertCreated()->json('data');
        $tone = pdCreate($this, 'Tone of voice', $copy['id'])->assertCreated()->json('data');
        pdCreate($this, 'Glossary', $copy['id'])->assertCreated();
        pdCreate($this, 'Too deep', $tone['id'])->assertStatus(422)->assertJsonValidationErrors('parent_id');

        $tree = pdTree($this);
        expect(array_column($tree['data'], 'title'))->toBe(['Project brief', 'Copy guidelines', 'Tone of voice', 'Glossary'])
            ->and($tree['data'][2]['parent_id'])->toBe($copy['id'])
            ->and($tree['meta']['can_edit'])->toBeTrue()
            ->and($brief['version'])->toBe(1);
    });

    it('saves with If-Match: the version steps, the last editor and time show; a stale save is 409 with the current page', function () {
        $doc = pdCreate($this, 'Copy guidelines')->json('data');
        pdSave($this, $doc['id'], 1, ['body' => pdBody('Max 42 characters.', 'Headlines')])->assertOk()->assertJsonPath('data.version', 2);
        $this->patchJson(Api::url($this->ws, "docs/{$doc['id']}"), ['title' => 'x'])->assertStatus(428);

        $this->travel(5)->minutes();
        $this->actingAs(Api::user($this->t['owner']));
        pdSave($this, $doc['id'], 2, ['body' => pdBody('Max 40 characters.', 'Headlines')])->assertOk();

        $this->actingAs(Api::user($this->t['member']));
        $conflict = pdSave($this, $doc['id'], 2, ['body' => pdBody('Mine.')])->assertStatus(409)->assertJsonPath('code', 'version_conflict')->json('current');
        expect($conflict['version'])->toBe(3)
            ->and($conflict['updated_by']['sub'])->toBe($this->t['owner'])
            ->and($conflict['body']['content'][1]['content'][0]['text'])->toBe('Max 40 characters.');

        $page = $this->getJson(Api::url($this->ws, "docs/{$doc['id']}"))->assertOk()->json('data');
        expect($page)->toMatchArray(['title' => 'Copy guidelines', 'version' => 3])
            ->and($page['updated_by']['sub'])->toBe($this->t['owner'])
            ->and($page['updated_at'])->toBe('2026-11-30T10:05:00+00:00')
            ->and($page['body']['content'][0])->toMatchArray(['type' => 'heading', 'attrs' => ['level' => 2]]);
    });

    it('keeps headings and embedded task cards, refuses raw HTML and unknown nodes', function () {
        $doc = pdCreate($this, 'Copy guidelines')->json('data');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Check DE / RU length', 'project_id' => $this->project['id']], Api::key())->json('data');
        $body = ['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 9], 'content' => [['type' => 'text', 'text' => 'H']]],
            ['type' => 'taskCard', 'attrs' => ['id' => $task['id'], 'workspace' => $this->ws['id']]],
            ['type' => 'taskCard', 'attrs' => ['id' => $task['id'], 'workspace' => '01HZZZZZZZZZZZZZZZZZZZZZZZ']],
        ]];
        $saved = pdSave($this, $doc['id'], 1, ['body' => $body])->assertOk()->json('data.body');
        expect($saved['content'])->toEqual([
            ['type' => 'heading', 'attrs' => ['level' => 3], 'content' => [['type' => 'text', 'text' => 'H']]],
            ['type' => 'taskCard', 'attrs' => ['id' => $task['id'], 'workspace' => $this->ws['id']]],
        ]);
        pdSave($this, $doc['id'], 2, ['body' => ['type' => 'doc', 'content' => [['type' => 'html', 'text' => '<script>']]]])->assertStatus(422);
        // A task comment does not take a heading (the allowlist for comments stays as it was).
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'H']]]]]], Api::key())->assertStatus(422);
    });

    it('keeps the last 50 versions with author and time; restoring one is a new version, undoable', function () {
        $doc = pdCreate($this, 'Notes')->json('data');
        for ($v = 1; $v <= 55; $v++) {
            pdSave($this, $doc['id'], $v, ['body' => pdBody("Text {$v}")])->assertOk();
        }
        $versions = $this->getJson(Api::url($this->ws, "docs/{$doc['id']}/versions"))->assertOk()->json('data');
        expect($versions)->toHaveCount(50)
            ->and($versions[0]['version'])->toBe(56)
            ->and($versions[0]['author']['sub'])->toBe($this->t['member'])
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_doc_versions')->where('doc_id', $doc['id'])->count()))->toBe(50);

        $old = collect($versions)->firstWhere('version', 10);
        $preview = $this->getJson(Api::url($this->ws, "docs/{$doc['id']}/versions/{$old['id']}"))->assertOk()->json('data');
        expect($preview['body']['content'][0]['content'][0]['text'])->toBe('Text 9');

        $this->postJson(Api::url($this->ws, "docs/{$doc['id']}/versions/{$old['id']}/restore"), [], Api::ifMatch(55))->assertStatus(409);
        $restored = $this->postJson(Api::url($this->ws, "docs/{$doc['id']}/versions/{$old['id']}/restore"), [], Api::ifMatch(56))->assertOk()->json();
        expect($restored['data']['version'])->toBe(57)->and($restored['data']['body']['content'][0]['content'][0]['text'])->toBe('Text 9');

        $this->postJson("/api/v1/undo/{$restored['undo_token']}")->assertOk();
        $page = $this->getJson(Api::url($this->ws, "docs/{$doc['id']}"))->json('data');
        expect($page['version'])->toBe(58)->and($page['body']['content'][0]['content'][0]['text'])->toBe('Text 55');
    });

    it('moves a page within its level and under another top page; never three levels deep', function () {
        $a = pdCreate($this, 'A')->json('data');
        $b = pdCreate($this, 'B')->json('data');
        $c = pdCreate($this, 'C', $b['id'])->json('data');
        $this->postJson(Api::url($this->ws, "docs/{$b['id']}/move"), ['parent_id' => null, 'position' => 0])->assertOk();
        expect(array_column(pdTree($this)['data'], 'title'))->toBe(['B', 'C', 'A']);
        $this->postJson(Api::url($this->ws, "docs/{$a['id']}/move"), ['parent_id' => $b['id'], 'position' => 0])->assertOk();
        expect(array_column(pdTree($this)['data'], 'title'))->toBe(['B', 'A', 'C']);
        // B has children: it cannot go under A (three levels); a page is not its own parent.
        $this->postJson(Api::url($this->ws, "docs/{$b['id']}/move"), ['parent_id' => $c['id'], 'position' => 0])->assertStatus(422);
        $this->postJson(Api::url($this->ws, "docs/{$c['id']}/move"), ['parent_id' => $c['id'], 'position' => 0])->assertStatus(422);
    });

    it('deletes a page with its subpages; Undo brings them back', function () {
        $parent = pdCreate($this, 'Copy guidelines')->json('data');
        pdCreate($this, 'Tone of voice', $parent['id'])->assertCreated();
        $undo = $this->deleteJson(Api::url($this->ws, "docs/{$parent['id']}"))->assertOk()->json('undo_token');
        expect(pdTree($this)['data'])->toBe([]);
        $this->getJson(Api::url($this->ws, "docs/{$parent['id']}"))->assertNotFound();
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect(array_column(pdTree($this)['data'], 'title'))->toBe(['Copy guidelines', 'Tone of voice']);
    });

    it('lets editors and up write; commenters and viewers read (403)', function () {
        $doc = pdCreate($this, 'Brief')->json('data');
        foreach (['editor' => true, 'commenter' => false, 'viewer' => false] as $role => $writes) {
            Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member2'])->delete());
            Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], $role);
            $this->actingAs(Api::user($this->t['member2']));
            $version = $this->getJson(Api::url($this->ws, "docs/{$doc['id']}"))->assertOk()->json('data.version');
            pdCreate($this, 'New')->assertStatus($writes ? 201 : 403);
            pdSave($this, $doc['id'], $version, ['title' => "Brief {$role}"])->assertStatus($writes ? 200 : 403);
            expect(pdTree($this)['meta']['can_edit'])->toBe($writes);
        }
    });

    it('is private with a private project: 404 to an outsider and to another workspace', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $doc = pdCreate($this, 'Plan', null, $private['id'])->json('data');
        pdSave($this, $doc['id'], 1, ['body' => pdBody('Quiet.')])->assertOk();
        $version = $this->getJson(Api::url($this->ws, "docs/{$doc['id']}/versions"))->json('data.0.id');

        foreach (['member2', 'guest'] as $outsider) {
            $this->actingAs(Api::user($this->t[$outsider]));
            $this->getJson(Api::url($this->ws, "projects/{$private['id']}/docs"))->assertNotFound();
            $this->getJson(Api::url($this->ws, "docs/{$doc['id']}"))->assertNotFound();
            pdSave($this, $doc['id'], 2, ['title' => 'x'])->assertNotFound();
            $this->getJson(Api::url($this->ws, "docs/{$doc['id']}/versions"))->assertNotFound();
            $this->getJson(Api::url($this->ws, "docs/{$doc['id']}/versions/{$version}"))->assertNotFound();
            $this->postJson(Api::url($this->ws, "docs/{$doc['id']}/versions/{$version}/restore"), [], Api::ifMatch(2))->assertNotFound();
            $this->postJson(Api::url($this->ws, "docs/{$doc['id']}/move"), ['parent_id' => null, 'position' => 0])->assertNotFound();
            $this->deleteJson(Api::url($this->ws, "docs/{$doc['id']}"))->assertNotFound();
            $this->postJson(Api::url($this->ws, "docs/{$doc['id']}/duplicate"), ['title' => 'Copy'], Api::key())->assertNotFound();
        }
        $other = Api::team('Bravo');
        $this->actingAs(Api::user($other['owner']));
        $this->getJson(Api::url($other['ws'], "docs/{$doc['id']}"))->assertNotFound();
    });
});

describe('page operations — M6.10 extra 8 (Figma 157:26356)', function () {
    it('duplicates a top page with its subpages right after it, each copy at v1 with its own history', function () {
        $brief = pdCreate($this, 'Project brief')->json('data');
        $plan = pdCreate($this, 'Content plan')->json('data');
        $de = pdCreate($this, 'DE copy', $plan['id'])->json('data');
        pdSave($this, $de['id'], 1, ['body' => pdBody('Week 1: hero.')])->assertOk();
        pdCreate($this, 'Launch checklist')->assertCreated();

        $copy = $this->postJson(Api::url($this->ws, "docs/{$plan['id']}/duplicate"), ['title' => 'Copy of Content plan'], Api::key())->assertCreated()->json('data');
        expect($copy)->toMatchArray(['title' => 'Copy of Content plan', 'parent_id' => null, 'version' => 1]);
        $tree = pdTree($this)['data'];
        expect(array_column($tree, 'title'))->toBe(['Project brief', 'Content plan', 'DE copy', 'Copy of Content plan', 'DE copy', 'Launch checklist']);
        $childCopy = $tree[4];
        expect($childCopy['parent_id'])->toBe($copy['id'])->and($childCopy['id'])->not->toBe($de['id']);
        expect($this->getJson(Api::url($this->ws, "docs/{$childCopy['id']}"))->json('data.body.content.0.content.0.text'))->toBe('Week 1: hero.');
        expect($this->getJson(Api::url($this->ws, "docs/{$childCopy['id']}/versions"))->json('data'))->toHaveCount(1);
        expect($brief['id'])->not->toBeEmpty();
    });

    it('duplicates a subpage under the same parent; viewers may not (403); the title is required (422)', function () {
        $plan = pdCreate($this, 'Content plan')->json('data');
        $de = pdCreate($this, 'DE copy', $plan['id'])->json('data');
        pdCreate($this, 'RU copy', $plan['id'])->json('data');
        $this->postJson(Api::url($this->ws, "docs/{$de['id']}/duplicate"), ['title' => ''], Api::key())->assertStatus(422);
        $this->postJson(Api::url($this->ws, "docs/{$de['id']}/duplicate"), ['title' => 'Copy of DE copy'], Api::key())->assertCreated()->assertJsonPath('data.parent_id', $plan['id']);
        expect(array_column(pdTree($this)['data'], 'title'))->toBe(['Content plan', 'DE copy', 'Copy of DE copy', 'RU copy']);

        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['member2'], 'viewer');
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "docs/{$de['id']}/duplicate"), ['title' => 'x'], Api::key())->assertForbidden();
    });

    it('moves to another parent or the top level with If-Match (409 when stale), keeping two levels; the tree gives each page its version', function () {
        $brief = pdCreate($this, 'Project brief')->json('data');
        $plan = pdCreate($this, 'Content plan')->json('data');
        pdCreate($this, 'DE copy', $plan['id'])->assertCreated();
        expect(pdTree($this)['data'][0]['version'])->toBe(1);

        $this->postJson(Api::url($this->ws, "docs/{$plan['id']}/move"), ['parent_id' => $brief['id'], 'position' => 0], Api::ifMatch(1))->assertStatus(422);
        pdSave($this, $brief['id'], 1, ['title' => 'Brief'])->assertOk();
        $this->postJson(Api::url($this->ws, "docs/{$brief['id']}/move"), ['parent_id' => $plan['id'], 'position' => 9], Api::ifMatch(1))->assertStatus(409)->assertJsonPath('current.version', 2);
        $this->postJson(Api::url($this->ws, "docs/{$brief['id']}/move"), ['parent_id' => $plan['id'], 'position' => 9], Api::ifMatch(2))->assertOk();
        expect(array_column(pdTree($this)['data'], 'title'))->toBe(['Content plan', 'DE copy', 'Brief']);
        $this->postJson(Api::url($this->ws, "docs/{$brief['id']}/move"), ['parent_id' => null, 'position' => 0], Api::ifMatch(2))->assertOk();
        expect(array_column(pdTree($this)['data'], 'title'))->toBe(['Brief', 'Content plan', 'DE copy']);
    });
});

describe('schema — E1/E2', function () {
    it('lets a file belong to a task, a post or (M7.2) a doc — exactly one (M6.10 extra 1), validated', function () {
        foreach (['files_one_owner_v2', 'files_post_id_foreign', 'files_doc_id_foreign'] as $name) {
            expect(DB::selectOne('select convalidated from pg_constraint where conname = ?', [$name])->convalidated)->toBeTrue();
        }
        expect(DB::selectOne("select pg_get_constraintdef(oid) as def from pg_constraint where conname = 'files_one_owner_v2'")->def)->toContain('num_nonnulls(task_id, post_id, doc_id)')
            // M7.2: the narrower two-owner CHECK was dropped in its own migration (the relaxing step).
            ->and(DB::selectOne("select count(*) as c from pg_constraint where conname = 'files_one_owner'")->c)->toBe(0);
    });

    it('makes comments.task_id nullable with post_id (and, since M6.6 B, pin_id) and a CHECK that exactly one is set', function () {
        $check = DB::selectOne("select convalidated, pg_get_constraintdef(oid) as def from pg_constraint where conname = 'comments_one_anchor'");
        expect($check->convalidated)->toBeTrue()
            ->and($check->def)->toContain('num_nonnulls(task_id, post_id, pin_id)')
            ->and(DB::selectOne("select count(*) as c from pg_constraint where conname = 'comments_one_parent'")->c)->toBe(0);
        $nullable = DB::selectOne("select is_nullable from information_schema.columns where table_name = 'comments' and column_name = 'task_id'");
        expect($nullable->is_nullable)->toBe('YES');
    });
});
