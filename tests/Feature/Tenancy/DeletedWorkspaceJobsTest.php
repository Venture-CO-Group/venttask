<?php

declare(strict_types=1);

use App\Modules\Files\Application\Jobs\ScanFile;
use App\Modules\Notifications\Application\Actions\NotifyDueTasks;
use App\Modules\Notifications\Application\Actions\SendStatusReminders;
use App\Modules\Notifications\Application\Actions\SendTaskReminders;
use App\Modules\Tenancy\Application\Actions\CheckGoogleAccess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

/*
 * M6.12 review S4: every scheduled path that skips a deleted workspace, run as in production — on the
 * owner connection, across all workspaces (RLS does not filter there, only the code does). A live
 * workspace with the same data is the control: it is still served. Committed rows, cleaned up after.
 */
beforeEach(function () {
    $this->owner = DB::connection('pgsql_owner');
    $this->now = new DateTimeImmutable('2026-12-02 10:00:00 UTC');
    $this->travelTo($this->now);
    $this->teams = ['gone' => Api::team('Alpha'), 'live' => Api::team('Bravo')];
    $this->tasks = [];
    foreach ($this->teams as $key => $t) {
        $this->actingAs(Api::user($t['owner']));
        $project = $this->postJson(Api::url($t['ws'], 'projects'), ['name' => "Launch {$key}"], Api::key())->assertCreated()->json('data');
        $this->tasks[$key] = $this->postJson(Api::url($t['ws'], 'tasks'), ['title' => "Report {$key}", 'project_id' => $project['id'], 'assignee_sub' => $t['member'], 'due_on' => '2026-12-02'], Api::key())->assertCreated()->json('data');
        // Older than a week, no status update: due for the Monday reminder.
        $this->owner->table('projects')->where('id', $project['id'])->update(['created_at' => '2026-11-01 10:00:00+00']);
    }
    $this->actingAs(Api::user($this->teams['gone']['owner']))->postJson(Api::url($this->teams['gone']['ws'], 'deletion'), ['name' => 'Alpha'], Api::key())->assertOk();
    expect($this->owner->table('workspaces')->where('id', $this->teams['gone']['ws']['id'])->value('deleted_at'))->not->toBeNull();
});

afterEach(function () {
    foreach ($this->teams as $t) {
        $this->owner->table('workspaces')->where('id', $t['ws']['id'])->delete(); // cascades
        $subs = array_values(array_filter($t, 'is_string'));
        $this->owner->table('oauth_connections')->whereIn('sub', $subs)->delete();
        $this->owner->table('notification_preferences')->whereIn('sub', $subs)->delete();
        $this->owner->table('user_profiles')->whereIn('sub', $subs)->delete();
    }
});

/** Notifications of this kind in each workspace (owner connection: every workspace). */
function jobsNotified(object $test, string $kind): array
{
    return array_map(fn (array $t): int => $test->owner->table('notifications')->where('workspace_id', $t['ws']['id'])->where('kind', $kind)->count(), $test->teams);
}

it('notifications:due tells nobody in a deleted workspace', function () {
    app(NotifyDueTasks::class)->run($this->owner, $this->now, 0);

    expect(jobsNotified($this, 'due_today'))->toBe(['gone' => 0, 'live' => 1]);
});

it('notifications:reminders skips a deleted workspace\'s reminders, set by hand or automatic', function () {
    foreach ($this->teams as $key => $t) {
        $this->owner->table('task_reminders')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $t['ws']['id'], 'task_id' => $this->tasks[$key]['id'], 'sub' => $t['member'],
            'remind_at' => '2026-12-02 09:59:00+00', 'state' => 'pending', 'auto' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->owner->table('notification_preferences')->updateOrInsert(['sub' => $t['member']], ['settings' => json_encode(['reminders' => ['on_due' => true, 'day_before' => false]]), 'updated_at' => now()]);
    }

    app(SendTaskReminders::class)->run($this->owner, $this->now);

    expect(jobsNotified($this, 'reminder'))->toBe(['gone' => 0, 'live' => 2]) // the one set by hand and the automatic one (on the due day)
        ->and($this->owner->table('task_reminders')->where('workspace_id', $this->teams['gone']['ws']['id'])->where('auto', true)->count())->toBe(0);
});

it('notifications:status-reminders reminds nobody in a deleted workspace', function () {
    app(SendStatusReminders::class)->run($this->owner, new DateTimeImmutable('2026-12-07 07:00:00 UTC'));

    expect(jobsNotified($this, 'status_reminder'))->toBe(['gone' => 0, 'live' => 1]);
});

it('files:rescan leaves a deleted workspace\'s files alone', function () {
    $files = [];
    foreach ($this->teams as $key => $t) {
        $files[$key] = (string) Str::ulid();
        $this->owner->table('files')->insert(['id' => $files[$key], 'workspace_id' => $t['ws']['id'], 'task_id' => $this->tasks[$key]['id'], 'uploaded_by' => $t['owner'], 'name' => 'a.pdf', 'mime' => 'application/pdf',
            'bytes' => 3, 'storage_key' => "{$t['ws']['id']}/{$this->tasks[$key]['id']}/{$files[$key]}", 'upload_status' => 'complete', 'scan_status' => 'unscanned', 'created_at' => now(), 'updated_at' => now()]);
    }
    Bus::fake([ScanFile::class]);

    Artisan::call('files:rescan');

    Bus::assertDispatched(ScanFile::class, fn (ScanFile $job): bool => str_contains(serialize($job), $files['live']));
    Bus::assertNotDispatched(ScanFile::class, fn (ScanFile $job): bool => str_contains(serialize($job), $files['gone']));
});

it('integrations:check-google does not confirm a deleted workspace\'s Google Drive', function () {
    foreach ($this->teams as $t) {
        $this->owner->table('workspace_integrations')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $t['ws']['id'], 'kind' => 'google_drive', 'enabled' => true,
            'allowed_domains' => json_encode(['example.test']), 'settings' => json_encode(['requested_at' => '2026-12-01T10:00:00Z']), 'created_at' => now(), 'updated_at' => now()]);
        $this->owner->table('oauth_connections')->insert(['id' => (string) Str::ulid(), 'sub' => $t['member'], 'provider' => 'google', 'account_domain' => 'example.test',
            'scopes' => 'drive.file', 'refresh_token_sealed' => 'sealed', 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(app(CheckGoogleAccess::class)->all($this->owner))->toBe(1);
    $verified = fn (string $key): bool => array_key_exists('verified_at', (array) json_decode((string) $this->owner->table('workspace_integrations')->where('workspace_id', $this->teams[$key]['ws']['id'])->value('settings'), true));
    expect($verified('gone'))->toBeFalse()->and($verified('live'))->toBeTrue();
});
