<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

/*
 * M6.6 E3 retention: a response keeps the submitter's name and e-mail for 12 months (final M6
 * review, H58; it was two years), then
 * forms:prune clears them (the response and its task stay). It runs as the owner role, so this test
 * commits its rows and cleans up (as PruneActivitiesTest).
 */
it('clears the submitter name and e-mail of responses older than the retention period, keeping newer ones and the task', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($t['ws'], 'projects'), ['name' => 'Intake'], Api::key())->json('data');
    $form = $this->postJson(Api::url($t['ws'], "projects/{$project['id']}/forms"), ['name' => 'Requests'], Api::key())->assertCreated()->json('data');
    $task = $this->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'From a form', 'project_id' => $project['id']], Api::key())->json('data.id');
    $owner = DB::connection('pgsql_owner');
    $row = fn ($at, $mail) => ['id' => (string) Str::ulid(), 'workspace_id' => $t['ws']['id'], 'form_id' => $form['id'], 'task_id' => $task, 'client_key' => Str::random(20), 'reference' => 'F-'.Str::upper(Str::random(8)), 'submitter_name' => 'Kiss Péter', 'submitter_email' => $mail, 'created_at' => $at];
    $owner->table('form_submissions')->insert([$row(now()->subDays(366), 'old@client.hu'), $row(now()->subDays(300), 'new@client.hu')]);

    try {
        Artisan::call('forms:prune');
        $rows = $owner->table('form_submissions')->where('form_id', $form['id'])->orderBy('created_at')->get();
        expect($rows[0]->submitter_email)->toBeNull()->and($rows[0]->submitter_name)->toBeNull()
            ->and($rows[1]->submitter_email)->toBe('new@client.hu')
            ->and($owner->table('tasks')->where('id', $task)->exists())->toBeTrue();
    } finally {
        $owner->table('form_submissions')->where('workspace_id', $t['ws']['id'])->delete();
    }
});
