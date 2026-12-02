<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Search\Application\Actions\IndexDocuments;
use App\Modules\Search\Domain\Contracts\SearchIndex;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Meilisearch\Client;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M2.5 (spec 7.6): ⌘K finds tasks, projects and people in my workspace or all of mine — only
 * from my current memberships, never a private item I may not see (the token filters, the server
 * checks again), accent- and case-insensitively. Against a real Meilisearch.
 */
beforeEach(function () {
    $this->prefix = 'test_'.Str::lower(Str::random(10)).'_';
    config(['scout.driver' => 'meilisearch', 'venttask.search.prefix' => $this->prefix]);
    app()->forgetInstance(SearchIndex::class);
    app(SearchIndex::class)->configure();

    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = makeProject($this, 'Launch');
    $this->task = makeTask($this, 'Send signed offer to Redrent', $this->project['id']);
    indexed();
});

afterEach(function () {
    $client = new Client((string) config('scout.meilisearch.host'), (string) config('scout.meilisearch.key'));
    foreach ([SearchIndex::TASKS, SearchIndex::PROJECTS, SearchIndex::DOCS] as $index) {
        $client->deleteIndex($this->prefix.$index);
    }
});

function makeProject(object $test, string $name, string $visibility = 'workspace', ?array $ws = null): array
{
    return $test->withHeaders(Api::key())->postJson(Api::url($ws ?? $test->ws, 'projects'), ['name' => $name, 'visibility' => $visibility])->assertCreated()->json('data');
}

function makeTask(object $test, string $title, ?string $projectId = null, ?array $ws = null): array
{
    return $test->withHeaders(Api::key())->postJson(Api::url($ws ?? $test->ws, 'tasks'), array_filter(['title' => $title, 'project_id' => $projectId]))->assertCreated()->json('data');
}

function indexed(): void
{
    app(DrainOutbox::class)->handle(500);
    app(SearchIndex::class)->waitForAll();
}

function find(object $test, string $as, string $q, string $workspace = 'all'): array
{
    $test->actingAs(Api::user($as));

    return $test->getJson('/api/v1/search?'.http_build_query(['q' => $q, 'workspace' => $workspace]))->assertOk()->json('data');
}

it('still finds tasks when an index is missing (a new index after a deploy without search:reindex), and creates it', function () {
    $client = new Client((string) config('scout.meilisearch.host'), (string) config('scout.meilisearch.key'));
    $client->waitForTask($client->deleteIndex($this->prefix.SearchIndex::DOCS)['taskUid']);

    $hits = find($this, $this->t['owner'], 'Redrent', $this->ws['id']);

    expect(array_column($hits['tasks'], 'id'))->toBe([$this->task['id']]);
    app(SearchIndex::class)->waitForAll();
    expect($client->getIndex($this->prefix.SearchIndex::DOCS)->getUid())->toBe($this->prefix.SearchIndex::DOCS);
});

it('creates only the missing index with its settings and leaves the existing ones alone (re-review N-3)', function () {
    $client = new Client((string) config('scout.meilisearch.host'), (string) config('scout.meilisearch.key'));
    $client->waitForTask($client->deleteIndex($this->prefix.SearchIndex::DOCS)['taskUid']);
    // A marker on an existing index: a full reconfigure would reset it.
    $tasks = $client->index($this->prefix.SearchIndex::TASKS);
    $client->waitForTask($tasks->updateFilterableAttributes(['workspace_id', 'in_project', 'open', 'readers', 'archived', 'zz_marker'])['taskUid']);

    find($this, $this->t['owner'], 'Redrent', $this->ws['id']);

    expect($tasks->getFilterableAttributes())->toContain('zz_marker')
        ->and($client->index($this->prefix.SearchIndex::DOCS)->getFilterableAttributes())->toEqualCanonicalizing(['workspace_id', 'open', 'readers', 'archived'])
        // the lock is given back
        ->and(Cache::lock('search:meili-create-missing:'.$this->prefix, 1)->get())->toBeTrue();
});

describe('⌘K search — M2.5', function () {
    it('finds a task by its title, description and comments, with its workspace and project', function () {
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Contract annex attached']]]]]], Api::ifMatchDescription(1, 1))->assertOk();
        $this->withHeaders(Api::key())->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Waiting for the notary']]]]]])->assertCreated();
        indexed();

        foreach (['offer', 'annex', 'notary', 'REDRENT'] as $q) {
            $hits = find($this, $this->t['member'], $q)['tasks'];
            expect($hits)->toHaveCount(1)
                ->and($hits[0])->toMatchArray(['id' => $this->task['id'], 'title' => 'Send signed offer to Redrent'])
                ->and($hits[0]['workspace'])->toBe(['id' => $this->ws['id'], 'slug' => $this->ws['slug'], 'name' => 'Alpha'])
                ->and($hits[0]['project']['name'])->toBe('Launch');
        }
        expect(find($this, $this->t['member'], 'launch')['projects'][0])->toMatchArray(['id' => $this->project['id'], 'name' => 'Launch', 'tasks' => 1]);
    });

    it('ignores accents and case: ő→o, ß→ss, ё→е', function () {
        makeTask($this, 'Előterjesztés a közgyűlésre', $this->project['id']);
        makeTask($this, 'Straße sperren', $this->project['id']);
        makeTask($this, 'Купить ёлку', $this->project['id']);
        indexed();

        expect(find($this, $this->t['owner'], 'eloterjesztes')['tasks'])->toHaveCount(1)
            ->and(find($this, $this->t['owner'], 'kozgyules')['tasks'])->toHaveCount(1)
            ->and(find($this, $this->t['owner'], 'strasse')['tasks'])->toHaveCount(1)
            ->and(find($this, $this->t['owner'], 'елку')['tasks'])->toHaveCount(1);
    });

    it('never finds a private project or its tasks for someone outside it — but its members and admins do', function () {
        $secret = makeProject($this, 'Secret merger', 'private');
        makeTask($this, 'Merger term sheet', $secret['id']);
        Api::addToProject($this->ws, $this->t['owner'], $secret['id'], $this->t['member2'], 'editor');
        indexed();
        app(IndexDocuments::class)->handle($this->ws['id'], projectIds: [$secret['id']], tasksOfProject: $secret['id']); // members changed
        app(SearchIndex::class)->waitForAll();

        expect(find($this, $this->t['member'], 'merger'))->toBe(['tasks' => [], 'projects' => [], 'people' => [], 'docs' => []])
            ->and(find($this, $this->t['member2'], 'merger')['tasks'])->toHaveCount(1)
            ->and(find($this, $this->t['member2'], 'merger')['projects'])->toHaveCount(1)
            ->and(find($this, $this->t['admin'], 'merger')['tasks'])->toHaveCount(1)
            ->and(find($this, $this->t['guest'], 'merger')['tasks'])->toBe([]);
    });

    it('never shows a private project as a task\'s chip to someone outside it', function () {
        $secret = makeProject($this, 'Acquisition', 'private');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_tasks')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'project_id' => $secret['id'], 'task_id' => $this->task['id'], 'section_id' => null, 'position' => 'a0', 'created_at' => now(), 'updated_at' => now()]));
        app(IndexDocuments::class)->handle($this->ws['id'], taskIds: [$this->task['id']]);
        app(SearchIndex::class)->waitForAll();

        expect(find($this, $this->t['member'], 'offer')['tasks'][0]['project']['name'])->toBe('Launch')
            ->and(json_encode(find($this, $this->t['member'], 'offer')))->not->toContain('Acquisition');
    });

    it('finds a private task (no project) only for its creator and assignee, not for admins', function () {
        $this->actingAs(Api::user($this->t['member']));
        $mine = makeTask($this, 'Dentist appointment');
        indexed();

        expect(find($this, $this->t['member'], 'dentist')['tasks'][0]['id'])->toBe($mine['id'])
            ->and(find($this, $this->t['owner'], 'dentist')['tasks'])->toBe([])
            ->and(find($this, $this->t['member2'], 'dentist')['tasks'])->toBe([]);
    });

    it('shows a guest only the projects they were added to', function () {
        expect(find($this, $this->t['guest'], 'offer')['tasks'])->toBe([]);
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'commenter');
        app(IndexDocuments::class)->handle($this->ws['id'], projectIds: [$this->project['id']], tasksOfProject: $this->project['id']);
        app(SearchIndex::class)->waitForAll();

        expect(find($this, $this->t['guest'], 'offer')['tasks'])->toHaveCount(1);
    });

    it('checks every hit against the database, even when the index is behind', function () {
        // The project turned private behind the index's back: the server still says no.
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('projects')->where('id', $this->project['id'])->update(['visibility' => 'private']));

        expect(find($this, $this->t['member'], 'offer')['tasks'])->toBe([])
            ->and(find($this, $this->t['owner'], 'offer')['tasks'])->toHaveCount(1);
    });

    it('searches only my current workspaces; one of them on request; another one is 404', function () {
        $other = Api::team('Beta');
        $this->actingAs(Api::user($other['owner']));
        $project = makeProject($this, 'Offers', ws: $other['ws']);
        makeTask($this, 'Offer for Beta', $project['id'], $other['ws']);
        Tenancy::join($other['ws'], $this->t['member'], 'member');
        indexed();

        expect(collect(find($this, $this->t['member'], 'offer')['tasks'])->pluck('workspace.name')->sort()->values()->all())->toBe(['Alpha', 'Beta'])
            ->and(collect(find($this, $this->t['member'], 'offer', $this->ws['id'])['tasks'])->pluck('workspace.name')->all())->toBe(['Alpha'])
            ->and(find($this, $this->t['member2'], 'offer')['tasks'])->toHaveCount(1); // not in Beta

        $this->actingAs(Api::user($this->t['member2']));
        $this->getJson('/api/v1/search?q=offer&workspace='.$other['ws']['id'])->assertNotFound();
    });

    it('leaves out the trash and archived projects, and finds people by name', function () {
        $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}"))->assertOk();
        indexed();
        expect(find($this, $this->t['owner'], 'offer')['tasks'])->toBe([]);

        makeTask($this, 'Old campaign brief', $this->project['id']);
        indexed();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('projects')->where('id', $this->project['id'])->update(['archived_at' => now()]));
        app(IndexDocuments::class)->handle($this->ws['id'], projectIds: [$this->project['id']], tasksOfProject: $this->project['id']);
        app(SearchIndex::class)->waitForAll();
        expect(find($this, $this->t['owner'], 'campaign')['tasks'])->toBe([])
            ->and(find($this, $this->t['owner'], 'launch')['projects'])->toBe([]);

        DB::table('user_profiles')->where('sub', $this->t['member2'])->update(['name' => 'Anna Kovács']);
        expect(find($this, $this->t['owner'], 'kovacs')['people'])->toBe([['sub' => $this->t['member2'], 'name' => 'Anna Kovács', 'workspace' => ['id' => $this->ws['id'], 'slug' => $this->ws['slug'], 'name' => 'Alpha']]]);
    });
});

describe('docs and messages in ⌘K — M6.6', function () {
    it('finds a project doc by title and text and a post by its words, private with the project', function () {
        $doc = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"), ['title' => 'Copy guidelines'], Api::key())->assertCreated()->json('data');
        $this->patchJson(Api::url($this->ws, "docs/{$doc['id']}"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Sentence case headlines']]]]]], Api::ifMatch(1))->assertOk();
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/posts"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hero photos arrived from Zsófi']]]]]], Api::key())->assertCreated();
        $private = makeProject($this, 'Board pack', 'private');
        $this->postJson(Api::url($this->ws, "projects/{$private['id']}/docs"), ['title' => 'Copy secrets'], Api::key())->assertCreated();
        indexed();

        $hits = find($this, $this->t['member'], 'headlines')['docs'];
        expect($hits)->toHaveCount(1)->and($hits[0])->toMatchArray(['id' => $doc['id'], 'kind' => 'doc', 'title' => 'Copy guidelines'])
            ->and($hits[0]['project'])->toBe(['id' => $this->project['id'], 'name' => 'Launch']);
        expect(find($this, $this->t['member'], 'zsofi')['docs'][0]['kind'])->toBe('post');
        // The private project's page: its owner finds it, a member who is not in it never does.
        expect(collect(find($this, $this->t['owner'], 'copy')['docs'])->pluck('title')->sort()->values()->all())->toBe(['Copy guidelines', 'Copy secrets'])
            ->and(collect(find($this, $this->t['member2'], 'copy')['docs'])->pluck('title')->all())->toBe(['Copy guidelines'])
            ->and(find($this, $this->t['guest'], 'copy')['docs'])->toBe([]);
    });

    it('forgets a deleted page and follows the project turning private', function () {
        $doc = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"), ['title' => 'Glossary'], Api::key())->assertCreated()->json('data');
        indexed();
        expect(find($this, $this->t['member2'], 'glossary')['docs'])->toHaveCount(1);

        $this->actingAs(Api::user($this->t['owner']));
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch(1))->assertOk();
        indexed();
        expect(find($this, $this->t['member2'], 'glossary')['docs'])->toBe([]);

        $this->actingAs(Api::user($this->t['owner']));
        $this->deleteJson(Api::url($this->ws, "docs/{$doc['id']}"))->assertOk();
        indexed();
        expect(find($this, $this->t['owner'], 'glossary')['docs'])->toBe([]);
    });
});

describe('a deleted workspace — M6.12', function () {
    it('is out of ⌘K for everyone at once, and the purge takes its documents out of the engine', function () {
        $beta = Api::team('Beta');
        $this->actingAs(Api::user($beta['owner']));
        $kept = makeTask($this, 'Redrent contract (other workspace)', null, $beta['ws']);
        indexed();
        $this->actingAs(Api::user($this->t['owner']))->postJson(Api::url($this->ws, 'deletion'), ['name' => 'Alpha'], Api::key())->assertOk();

        expect(find($this, $this->t['owner'], 'Redrent')['tasks'])->toBe([])
            ->and(find($this, $this->t['member'], 'Launch')['projects'])->toBe([]);

        app(SearchIndex::class)->deleteWorkspace($this->ws['id']);
        app(SearchIndex::class)->waitForAll();
        $client = new Client((string) config('scout.meilisearch.host'), (string) config('scout.meilisearch.key'));
        $mine = fn (string $index, string $ws): int => $client->index($this->prefix.$index)->search('', ['filter' => "workspace_id = '{$ws}'"])->getEstimatedTotalHits();
        expect($mine(SearchIndex::TASKS, $this->ws['id']))->toBe(0)
            ->and($mine(SearchIndex::PROJECTS, $this->ws['id']))->toBe(0)
            ->and($mine(SearchIndex::TASKS, $beta['ws']['id']))->toBe(1)
            ->and(array_column(find($this, $beta['owner'], 'Redrent')['tasks'], 'id'))->toBe([$kept['id']]);
    });
});
