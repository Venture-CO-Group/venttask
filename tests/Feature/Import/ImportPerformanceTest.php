<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M4 DoD (spec 11.4 / fejlesztési terv 10): 10 000 tasks from a file in at most 5 minutes. A
 * generated Asana JSON — a tenth of them subtasks, labels, a select field — runs in the test.
 */
it('imports 10 000 tasks well within five minutes', function () {
    $storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $storage);
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    $project = ['gid' => 'p-big', 'name' => 'Big', 'resource_type' => 'project'];
    $data = [];
    for ($i = 1; $i <= 9000; $i++) {
        $data[] = [
            'gid' => "t{$i}", 'name' => "Task {$i}", 'resource_type' => 'task', 'completed' => $i % 3 === 0, 'completed_at' => $i % 3 === 0 ? '2026-05-01T10:00:00.000Z' : null,
            'due_on' => '2026-06-01', 'notes' => "Line one of {$i}\nLine two", 'projects' => [$project],
            'memberships' => [['project' => $project, 'section' => ['gid' => 's'.($i % 8), 'name' => 'Section '.($i % 8)]]],
            'tags' => [['gid' => 'g'.($i % 5), 'name' => 'tag-'.($i % 5)]],
            'custom_fields' => [['gid' => 'cf1', 'name' => 'Stage', 'resource_subtype' => 'enum', 'enum_value' => ['gid' => 'e'.($i % 4), 'name' => 'Stage '.($i % 4)]]],
            'subtasks' => $i <= 1000 ? [['gid' => "s{$i}", 'name' => "Sub {$i}", 'resource_type' => 'task', 'parent' => ['gid' => "t{$i}"], 'projects' => []]] : [],
        ];
    }
    $bytes = (string) json_encode(['data' => $data]);
    $run = $this->postJson(Api::url($t['ws'], 'imports'), [], Api::key())->json('data.id');
    $file = $this->postJson(Api::url($t['ws'], "imports/{$run}/files"), ['name' => 'big.json', 'bytes' => strlen($bytes)], Api::key())->json('data.id');
    $storage->arrive(Api::inScope($t['ws'], $t['owner'], fn () => (string) DB::table('import_sources')->where('id', $file)->value('file_key')), $bytes);
    $this->postJson(Api::url($t['ws'], "imports/{$run}/files/{$file}/uploaded"))->assertOk();
    $this->putJson(Api::url($t['ws'], "imports/{$run}/mapping"), ['people' => [], 'fields' => []])->assertOk();
    $this->putJson(Api::url($t['ws'], "imports/{$run}/options"), ['completed' => 'all', 'visibility' => 'workspace', 'keep_dates' => true, 'milestones' => true, 'email_report' => false, 'targets' => []])->assertOk();

    $started = microtime(true);
    $this->postJson(Api::url($t['ws'], "imports/{$run}/start"))->assertStatus(202);
    $seconds = microtime(true) - $started;

    $report = $this->getJson(Api::url($t['ws'], "imports/{$run}"))->json('data.report.files.0');
    fwrite(STDERR, sprintf("\n10 000 tasks imported in %.1f s\n", $seconds));
    expect($report['created'])->toBe(10000)->and($report['subtasks'])->toBe(1000)->and($seconds)->toBeLessThan(120.0); // the spec allows 300 s; locally it takes ~20 s — this catches a regression early
})->group('performance');
