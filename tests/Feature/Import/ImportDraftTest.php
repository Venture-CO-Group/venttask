<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M4.1 (spec 11.2 steps 1–2, uiux 5.10): the source file goes to the storage on a presigned URL,
 * is recognised, previewed and counted; the draft stays until it is used or discarded.
 */
beforeEach(function () {
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
});

function importDraft(object $test): string
{
    return $test->run ??= $test->postJson(Api::url($test->ws, 'imports'), [], Api::key())->assertCreated()->json('data.id');
}

/** Adds a file to the draft import, puts its bytes where the presigned URL points, and says it arrived. */
function importFile(object $test, string $path, ?string $name = null): TestResponse
{
    $bytes = (string) file_get_contents(base_path($path));
    $run = importDraft($test);
    $file = $test->postJson(Api::url($test->ws, "imports/{$run}/files"), ['name' => $name ?? basename($path), 'bytes' => strlen($bytes)], Api::key())->assertCreated()->json('data.id');
    $test->storage->arrive(Api::inScope($test->ws, $test->t['owner'], fn () => (string) DB::table('import_sources')->where('id', $file)->value('file_key')), $bytes);
    $test->lastFile = $file;

    return $test->postJson(Api::url($test->ws, "imports/{$run}/files/{$file}/uploaded"));
}

function importedFile(TestResponse $response, object $test): array
{
    return collect($response->json('data.files'))->firstWhere('id', $test->lastFile);
}

it('takes several files into one import, recognises each and counts what it holds', function () {
    $json = importedFile(importFile($this, 'docs/fixtures/asana/szabadsag-2026.json')->assertOk(), $this);
    expect($json['status'])->toBe('ready')->and($json['format'])->toBe('asana_json')
        ->and($json['detection']['rows'])->toBe(82)->and(count($json['detection']['preview']['rows']))->toBe(20)
        ->and($json['counts'])->toMatchArray(['tasks' => 82, 'sections' => 18, 'completed' => 60]);
    $csv = importedFile(importFile($this, 'docs/fixtures/asana/szabadsag-2026.csv')->assertOk(), $this);
    expect([$csv['format'], $csv['detection']['encoding']])->toBe(['asana_csv', 'utf-8-bom']);
    expect(collect($this->getJson(Api::url($this->ws, "imports/{$this->run}"))->json('data.files'))->pluck('format')->all())->toBe(['asana_json', 'asana_csv']);
});

it('recognises a generic CSV, guesses its columns, and recounts when they are changed', function () {
    $file = importedFile(importFile($this, 'tests/Fixtures/import/generic-cp1250.csv')->assertOk(), $this);
    expect([$file['format'], $file['detection']['encoding'], $file['detection']['delimiter']])->toBe(['generic_csv', 'windows-1250', ';'])
        ->and($file['columns']['title'])->toBe('Feladat')->and($file['counts']['tasks'])->toBe(2)->and($file['counts']['fields'])->toBe(1);

    $url = Api::url($this->ws, "imports/{$this->run}/files/{$file['id']}/columns");
    $changed = collect($this->putJson($url, ['columns' => ['title' => 'Leírás'], 'skip' => ['Óra']])->assertOk()->json('data.files'))->firstWhere('id', $file['id']);
    expect($changed['columns'])->toEqual(['title' => 'Leírás', 'skip' => 'Óra'])->and($changed['counts']['tasks'])->toBe(1);
    $this->putJson($url, ['columns' => ['title' => 'Nincs ilyen']])->assertUnprocessable();
});

it('tells a file it cannot read, and refuses what is not a CSV or JSON, too large, or the 51st', function () {
    $unreadable = importedFile(importFile($this, 'docs/fixtures/asana/README.md', 'notes.json')->assertOk(), $this);
    expect([$unreadable['status'], $unreadable['error_code']])->toBe(['unreadable', 'import_unreadable']);
    $files = Api::url($this->ws, "imports/{$this->run}/files");
    $this->postJson($files, ['name' => 'sheet.xlsx', 'bytes' => 10], Api::key())->assertUnprocessable()->assertJsonPath('code', 'import_unreadable');
    $this->postJson($files, ['name' => 'big.csv', 'bytes' => 60 * 1024 * 1024], Api::key())->assertStatus(413)->assertJsonPath('code', 'import_too_large');
    foreach (range(2, 50) as $n) {
        $this->postJson($files, ['name' => "p{$n}.csv", 'bytes' => 10], Api::key())->assertCreated();
    }
    $this->postJson($files, ['name' => 'p51.csv', 'bytes' => 10], Api::key())->assertUnprocessable()->assertJsonPath('code', 'import_too_many_files');
});

it('keeps the draft until it is discarded — then its files go too; one file can go alone', function () {
    importFile($this, 'tests/Fixtures/import/asana-rich.json');
    $first = $this->lastFile;
    importFile($this, 'tests/Fixtures/import/asana-subtasks.csv');
    $keys = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('import_sources')->where('run_id', $this->run)->pluck('file_key', 'id')->all());
    $this->deleteJson(Api::url($this->ws, "imports/{$this->run}/files/{$first}"))->assertOk()->assertJsonCount(1, 'data.files');
    expect($this->storage->exists($keys[$first]))->toBeFalse();

    expect(collect($this->getJson(Api::url($this->ws, 'imports'))->assertOk()->json('data'))->pluck('id')->all())->toContain($this->run);
    $this->deleteJson(Api::url($this->ws, "imports/{$this->run}"))->assertOk();
    expect($this->storage->exists($keys[$this->lastFile]))->toBeFalse();
    $this->getJson(Api::url($this->ws, "imports/{$this->run}"))->assertNotFound();
});

it('is for owners and admins only; another workspace\'s import does not exist', function () {
    importFile($this, 'tests/Fixtures/import/asana-rich.json');
    $this->actingAs(Api::user($this->t['admin']));
    $this->getJson(Api::url($this->ws, "imports/{$this->run}"))->assertOk();
    $this->get("/w/{$this->ws['slug']}/import/{$this->run}")->assertOk();
    foreach (['member', 'guest'] as $role) {
        $this->actingAs(Api::user($this->t[$role]));
        $this->getJson(Api::url($this->ws, 'imports'))->assertForbidden();
        $this->postJson(Api::url($this->ws, 'imports'), [], Api::key())->assertForbidden();
        $this->get("/w/{$this->ws['slug']}/import")->assertNotFound();
    }
    $other = Api::team('Beta');
    $this->actingAs(Api::user($other['owner']));
    $this->getJson(Api::url($other['ws'], "imports/{$this->run}"))->assertNotFound();
    $this->deleteJson(Api::url($other['ws'], "imports/{$this->run}"))->assertNotFound();
});
