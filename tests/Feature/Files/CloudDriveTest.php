<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Files\Application\Actions\CloudDriveConnections;
use App\Modules\Files\Application\Actions\DriveLinks;
use App\Modules\Files\Application\Jobs\FinishCloudDriveDisconnect;
use App\Modules\Files\Application\Queries\CloudDriveData;
use App\Modules\Files\Domain\CloudDrive\CloudDriveItem;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Tenancy\Application\Actions\CheckGoogleAccess;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\FakeCloudDriveLinker;
use Tests\Support\FakeSecretSealer;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.8 part B — G1 Google Drive (spec 23.8; Figma 146:24278, 146:24601, 136:17085 + dev notes).
 * Owners and admins turn Drive on per workspace and may limit it to Google Workspace domains. A member
 * connects their own Google account (OAuth code + PKCE, single-use state bound to them, drive.file only
 * — anything broader is refused and revoked), the refresh token sealed; the picker gets a short-lived
 * token after every check. Linked items are what Google's API says (ids only from the browser), on
 * Drive's own hosts, never content. Links are tenant data under the task's visibility (rule 2), removed
 * with an Undo, and stay as plain links when Drive is turned off. The grant goes on disconnect (after
 * the Undo), erasure and the last membership's end.
 */
beforeEach(function () {
    $this->drive = new FakeCloudDriveLinker;
    app()->instance(CloudDriveLinker::class, $this->drive);
    app()->instance(SecretSealer::class, new FakeSecretSealer);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch'], Api::key())->json('data');
    $this->task = (string) $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hero copy', 'project_id' => $this->project['id']], Api::key())->assertCreated()->json('data.id');
    foreach (['member', 'member2'] as $who) {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t[$who], 'commenter');
    }
});

function drvSettings(object $test, array $changes, ?string $as = null): TestResponse
{
    $test->actingAs(Api::user($as ?? $test->t['owner']));

    return $test->patchJson(Api::url($test->ws, 'workspace-integrations/google_drive'), $changes);
}

/** Connects $sub's Google account through the whole redirect dance; returns the callback response. */
function drvConnect(object $test, string $sub, ?string $return = null, ?callable $tamper = null): TestResponse
{
    $test->actingAs(Api::user($sub));
    $start = $test->get('/w/'.$test->ws['slug'].'/integrations/google/connect'.($return === null ? '' : '?return='.rawurlencode($return)));
    $start->assertRedirect();
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $q);
    $query = ['state' => $q['state'] ?? '', 'code' => $q['fake_code'] ?? ''];
    if ($tamper !== null) {
        $query = $tamper($query);
    }

    return $test->get('/integrations/google/callback?'.http_build_query($query));
}

function drvLink(object $test, array $ids, ?string $as = null, ?string $task = null): TestResponse
{
    $test->actingAs(Api::user($as ?? $test->t['member']));

    return $test->postJson(Api::url($test->ws, 'tasks/'.($task ?? $test->task).'/drive-links'), ['ids' => $ids], Api::key());
}

describe('workspace switch (dev note 1)', function () {
    it('lets owners and admins turn Drive on with allowed domains, members only read, guests see nothing', function () {
        drvSettings($this, ['enabled' => true, 'allowed_domains' => ['@VentureCo.Group', 'civilut.hu', 'civilut.hu']])->assertOk()
            ->assertJsonPath('data', ['enabled' => true, 'allowed_domains' => ['ventureco.group', 'civilut.hu']]);
        drvSettings($this, ['allowed_domains' => []], $this->t['admin'])->assertOk()->assertJsonPath('data.enabled', true);
        drvSettings($this, ['enabled' => false], $this->t['member'])->assertForbidden();
        drvSettings($this, ['enabled' => false], $this->t['guest'])->assertForbidden();

        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, 'workspace-integrations'))->assertOk()
            ->assertJsonPath('data.can_manage', false)->assertJsonPath('data.google_drive.enabled', true)->assertJsonPath('data.google_drive.available', true)
            ->assertJsonPath('data.calendar.ready', true)->assertJsonPath('data.email.accepting', false);
        $this->get('/w/'.$this->ws['slug'].'/settings/workspace-integrations')->assertOk();
        $this->actingAs(Api::user($this->t['guest']));
        $this->getJson(Api::url($this->ws, 'workspace-integrations'))->assertNotFound();
        $this->get('/w/'.$this->ws['slug'].'/settings/workspace-integrations')->assertNotFound();

        $audit = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'workspace_integration.google_drive_updated')->count());
        expect($audit)->toBe(2);
    });

    it('waits for the Google admin after Connect for a domain, until a member of it links (M6.10, Figma 161:26638)', function () {
        drvSettings($this, ['enabled' => true, 'allowed_domains' => ['ventureco.group']])->assertOk();
        $state = fn (string $as) => $this->actingAs(Api::user($as))->getJson(Api::url($this->ws, 'workspace-integrations'))->assertOk()->json('data.google_drive');
        $owner = $state($this->t['owner']);
        expect($owner['status'])->toBe('pending')
            ->and($owner['requested_at'])->toBeString()
            ->and($owner['enabled_by'])->toBeString();
        expect($state($this->t['member'])['client_id'])->toBeNull();

        // Check now: nobody linked yet → still waiting; a member only reads (never checks).
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, 'workspace-integrations/google_drive/check'))->assertForbidden();
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson(Api::url($this->ws, 'workspace-integrations/google_drive/check'))->assertOk()->assertJsonPath('data.status', 'pending');

        // A member's account of the domain links: the 15-minute run confirms it.
        drvConnect($this, $this->t['member'])->assertRedirect();
        // (the command runs this on the owner connection; the test's transaction is on the default one)
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => app(CheckGoogleAccess::class)->all(DB::connection())))->toBe(1);
        expect($state($this->t['owner'])['status'])->toBe('on');

        // Off, then on for any account: on at once, nothing to wait for.
        drvSettings($this, ['enabled' => false])->assertOk();
        expect($state($this->t['owner'])['status'])->toBe('off');
        drvSettings($this, ['enabled' => true, 'allowed_domains' => []])->assertOk();
        expect($state($this->t['owner'])['status'])->toBe('on');
    });

    it('refuses a malformed domain, too many domains and an unknown kind', function () {
        drvSettings($this, ['allowed_domains' => ['not a domain']])->assertStatus(422);
        drvSettings($this, ['allowed_domains' => ['https://evil.example/']])->assertStatus(422);
        drvSettings($this, ['allowed_domains' => array_map(fn ($i) => "d{$i}.example", range(1, 21))])->assertStatus(422);
        $this->patchJson(Api::url($this->ws, 'workspace-integrations/dropbox'), ['enabled' => true])->assertNotFound(); // M6.9: "ai" is a kind now
    });

    it('keeps another workspace\'s switch out of reach (404)', function () {
        $other = Tenancy::workspace('Bravo', [$this->t['owner'] => 'owner']);
        drvSettings($this, ['enabled' => true])->assertOk();
        $outsider = Tenancy::sub();
        Tenancy::profile($outsider);
        $this->actingAs(Api::user($outsider));
        $this->getJson(Api::url($this->ws, 'workspace-integrations'))->assertNotFound();
        $this->actingAs(Api::user($this->t['owner']));
        $this->getJson(Api::url($other, 'workspace-integrations'))->assertOk()->assertJsonPath('data.google_drive.enabled', false);
    });
});

describe('connecting a Google account (OAuth + PKCE, drive.file only)', function () {
    beforeEach(fn () => drvSettings($this, ['enabled' => true])->assertOk());

    it('connects with a single-use state bound to the person, seals the refresh token and returns to the page', function () {
        $back = '/w/'.$this->ws['slug'].'/p/'.$this->project['id'].'?task='.$this->task;
        drvConnect($this, $this->t['member'], $back)->assertRedirect($back.'&drive=connected');

        $row = DB::table('oauth_connections')->where('sub', $this->t['member'])->first();
        expect($row)->not->toBeNull()
            ->and($row->account_email)->toBe('tamas@ventureco.group')->and($row->account_domain)->toBe('ventureco.group')
            ->and($row->refresh_token_sealed)->not->toContain('refresh-');
        $this->getJson(Api::url($this->ws, 'me/drive'))->assertOk()->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.email', 'tamas@ventureco.group')->assertJsonMissingPath('data.refresh_token');
    });

    it('refuses a missing, unknown, reused or someone else\'s state', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->get('/integrations/google/callback?code=x')->assertRedirect('/app?drive_error=drive_handshake_failed');
        $this->get('/integrations/google/callback?state=forged&code=x')->assertRedirect('/app?drive_error=drive_handshake_failed');

        $captured = [];
        drvConnect($this, $this->t['member'], tamper: function ($q) use (&$captured) {
            $captured = $q;

            return $q;
        })->assertRedirect();
        $this->get('/integrations/google/callback?'.http_build_query($captured))->assertRedirect('/app?drive_error=drive_handshake_failed');

        drvConnect($this, $this->t['member2'], tamper: function ($q) {
            $this->actingAs(Api::user($this->t['member'])); // the victim's browser lands with the attacker's state

            return $q;
        })->assertRedirect('/app?drive_error=drive_handshake_failed');
        expect(DB::table('oauth_connections')->where('sub', $this->t['member2'])->count())->toBe(0);
    });

    it('refuses a PKCE verifier that does not match (the code alone is not enough)', function () {
        drvConnect($this, $this->t['member'], tamper: fn ($q) => [...$q, 'code' => 'code-999'])->assertRedirect('/w/'.$this->ws['slug'].'?drive_error=drive_handshake_failed');
        expect(DB::table('oauth_connections')->count())->toBe(0);
    });

    it('treats a refused consent as cancelled, not as an error', function () {
        drvConnect($this, $this->t['member'], tamper: fn ($q) => ['state' => $q['state'], 'error' => 'access_denied'])
            ->assertRedirect('/w/'.$this->ws['slug'].'?drive=cancelled');
    });

    it('refuses and revokes a grant broader than drive.file, or one without it', function (array $scopes) {
        $this->drive->scopes = $scopes;
        drvConnect($this, $this->t['member'])->assertRedirect('/w/'.$this->ws['slug'].'?drive_error=drive_scope_refused');
        expect(DB::table('oauth_connections')->count())->toBe(0)->and($this->drive->revoked)->toHaveCount(1);
    })->with([
        'drive' => [['https://www.googleapis.com/auth/drive.file', 'https://www.googleapis.com/auth/drive', 'openid', 'email']],
        'drive.readonly' => [['https://www.googleapis.com/auth/drive.readonly', 'https://www.googleapis.com/auth/drive.file']],
        'no drive.file' => [['openid', 'email']],
        'something else' => [['https://www.googleapis.com/auth/drive.file', 'https://www.googleapis.com/auth/gmail.readonly']],
    ]);

    it('refuses and revokes an account outside the allowed domains (the ID token\'s hd), a consumer account too', function () {
        drvSettings($this, ['allowed_domains' => ['civilut.hu']])->assertOk();
        drvConnect($this, $this->t['member'])->assertRedirect('/w/'.$this->ws['slug'].'?drive_error=drive_domain_not_allowed');
        $this->drive->domain = null;
        drvConnect($this, $this->t['member'])->assertRedirect('/w/'.$this->ws['slug'].'?drive_error=drive_domain_not_allowed');
        $this->drive->domain = 'civilut.hu';
        drvConnect($this, $this->t['member'])->assertRedirect('/w/'.$this->ws['slug'].'?drive=connected');
        expect($this->drive->revoked)->toHaveCount(2)->and(DB::table('oauth_connections')->count())->toBe(1);
    });

    it('keeps the way back inside the workspace (no open redirect)', function () {
        foreach (['https://evil.example/', '//evil.example', '/w/other-ws/p', '/app', '/w/'.$this->ws['slug'].'//evil.example'] as $bad) {
            drvConnect($this, $this->t['member'], $bad)->assertRedirect('/w/'.$this->ws['slug'].'?drive=connected');
        }
    });

    it('does not start while Drive is off here, or while Google is not set up', function () {
        $this->actingAs(Api::user($this->t['member']));
        drvSettings($this, ['enabled' => false])->assertOk();
        $this->actingAs(Api::user($this->t['member']));
        $this->get('/w/'.$this->ws['slug'].'/integrations/google/connect')->assertRedirect('/w/'.$this->ws['slug'].'?drive_error=drive_disabled');
        drvSettings($this, ['enabled' => true])->assertOk();
        $this->drive->available = false;
        $this->actingAs(Api::user($this->t['member']));
        $this->get('/w/'.$this->ws['slug'].'/integrations/google/connect')->assertRedirect('/w/'.$this->ws['slug'].'?drive_error=drive_unavailable');
    });

    it('replaces an earlier connection and revokes its grant', function () {
        drvConnect($this, $this->t['member'])->assertRedirect();
        drvConnect($this, $this->t['member'])->assertRedirect();
        expect(DB::table('oauth_connections')->where('sub', $this->t['member'])->count())->toBe(1)
            ->and($this->drive->revoked)->toHaveCount(1)->and($this->drive->revoked[0])->toStartWith('refresh-1-');
    });
});

describe('the picker token', function () {
    beforeEach(fn () => drvSettings($this, ['enabled' => true])->assertOk());

    it('gives a short-lived access token and the picker\'s public config — never the refresh token or the secret', function () {
        drvConnect($this, $this->t['member']);
        $res = $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertOk();
        expect($res->json('data'))->toHaveKeys(['access_token', 'expires_at', 'client_id', 'api_key', 'app_id', 'max_items'])
            ->and($res->json('data.access_token'))->toStartWith('access-for-')
            ->and($res->getContent())->not->toContain('"refresh')->not->toContain('client_secret');
        expect($res->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('answers each refusal with its own code', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertStatus(409)->assertJsonPath('code', 'drive_not_connected');
        drvConnect($this, $this->t['member']);
        drvSettings($this, ['allowed_domains' => ['civilut.hu']])->assertOk();
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertForbidden()->assertJsonPath('code', 'drive_domain_not_allowed');
        drvSettings($this, ['enabled' => false, 'allowed_domains' => []])->assertOk();
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertForbidden()->assertJsonPath('code', 'drive_disabled');
        $this->drive->available = false;
        $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertStatus(503)->assertJsonPath('code', 'drive_unavailable');
    });

    it('asks to connect again when Google no longer honours the grant, and the new grant replaces it', function () {
        drvConnect($this, $this->t['member']);
        $this->drive->honoured = false;
        $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertStatus(409)->assertJsonPath('code', 'drive_not_connected');
        $this->drive->honoured = true;
        drvConnect($this, $this->t['member']);
        $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertOk();
        expect(DB::table('oauth_connections')->count())->toBe(1);
    });

    it('never writes a token into the log', function () {
        $logged = [];
        Log::listen(function ($event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $this->drive->scopes = ['https://www.googleapis.com/auth/drive'];
        drvConnect($this, $this->t['member']);
        $this->drive->scopes = ['https://www.googleapis.com/auth/drive.file'];
        drvConnect($this, $this->t['member']);
        $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertOk();
        $this->drive->honoured = false;
        $this->postJson(Api::url($this->ws, 'me/drive/picker'));
        expect(implode("\n", $logged))->not->toContain('refresh-')->not->toContain('access-for-');
    });
});

describe('Drive links on a task (dev note 2)', function () {
    beforeEach(function () {
        drvSettings($this, ['enabled' => true])->assertOk();
        drvConnect($this, $this->t['member']);
        $this->drive->put('1AbCdEfGhIjKlMnOp', 'Hero photos', 'folder');
        $this->drive->put('1DocDocDocDocDoc0', 'Copy deck v4');
    });

    it('stores what Google says about the picked items, lists them, and makes one link per item', function () {
        drvLink($this, ['1AbCdEfGhIjKlMnOp', '1DocDocDocDocDoc0', '1AbCdEfGhIjKlMnOp'])->assertCreated()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.kind', 'folder')->assertJsonPath('data.0.name', 'Hero photos')
            ->assertJsonPath('data.0.web_view_link', 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOp')
            ->assertJsonPath('data.1.kind', 'file')->assertJsonPath('data.0.can.remove', true);
        drvLink($this, ['1DocDocDocDocDoc0'])->assertCreated()->assertJsonCount(2, 'data');

        $this->actingAs(Api::user($this->t['member2']));
        $list = $this->getJson(Api::url($this->ws, 'tasks/'.$this->task.'/files'))->assertOk()
            ->assertJsonCount(2, 'drive_links')->assertJsonPath('drive_links.0.can.remove', false)
            ->assertJsonPath('meta.drive', ['enabled' => true, 'available' => true, 'connected' => false]);
        expect($list->json('drive_links.0'))->not->toHaveKey('icon'); // local glyphs, no remote image
        $stored = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('drive_links')->where('drive_id', '1AbCdEfGhIjKlMnOp')->first());
        expect($stored->icon)->toStartWith('https://drive-thirdparty.googleusercontent.com/')->and($stored->linked_by)->toBe($this->t['member']);
    });

    it('refuses an item Google does not show, a link off Drive\'s hosts, and a malformed id — nothing stored', function () {
        drvLink($this, ['1UnknownUnknown00'])->assertStatus(422)->assertJsonPath('code', 'drive_item_refused');
        foreach (['http://drive.google.com/x', 'https://drive.google.com.evil.example/x', 'https://evil.example/drive.google.com', 'https://user@drive.google.com/x', 'https://drive.google.com:8443/x', 'javascript:alert(1)'] as $i => $bad) {
            $this->drive->put("1BadLinkBadLink{$i}0", 'Bad', 'file', $bad);
            drvLink($this, ['1DocDocDocDocDoc0', "1BadLinkBadLink{$i}0"])->assertStatus(422);
        }
        drvLink($this, ['../../etc'])->assertStatus(422);
        drvLink($this, array_map(fn ($i) => sprintf('1Many%012d', $i), range(1, 21)))->assertStatus(422);
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('drive_links')->count()))->toBe(0);
    });

    it('keeps an icon only from Google\'s icon host', function () {
        $this->drive->put('1IconIconIconIco0', 'Sheet', 'file', null, 'https://evil.example/pixel.png');
        drvLink($this, ['1IconIconIconIco0'])->assertCreated();
        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('drive_links')->value('icon')))->toBeNull();
    });

    it('follows the task\'s visibility and the project roles (rule 2)', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = (string) $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $secret['id']], Api::key())->json('data.id');
        drvLink($this, ['1DocDocDocDocDoc0'], task: $hidden)->assertNotFound();
        $this->getJson(Api::url($this->ws, 'tasks/'.$hidden.'/files'))->assertNotFound();

        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->update(['role' => 'viewer']));
        drvLink($this, ['1DocDocDocDocDoc0'])->assertForbidden();
    });

    it('removes with an Undo — the one who linked or an editor, not another commenter', function () {
        $id = drvLink($this, ['1DocDocDocDocDoc0'])->json('data.0.id');
        $this->actingAs(Api::user($this->t['member2']));
        $this->deleteJson(Api::url($this->ws, "drive-links/{$id}"))->assertForbidden();
        $this->actingAs(Api::user($this->t['member']));
        $token = $this->deleteJson(Api::url($this->ws, "drive-links/{$id}"))->assertOk()->json('undo_token');
        $this->getJson(Api::url($this->ws, 'tasks/'.$this->task.'/files'))->assertJsonCount(0, 'drive_links');
        $this->postJson("/api/v1/undo/{$token}")->assertSuccessful();
        $this->getJson(Api::url($this->ws, 'tasks/'.$this->task.'/files'))->assertJsonCount(1, 'drive_links');
        $this->actingAs(Api::user($this->t['owner']));
        $this->deleteJson(Api::url($this->ws, "drive-links/{$id}"))->assertOk();
    });

    it('keeps the links as plain links when Drive is turned off (or Google is not set up), and makes no new one', function () {
        drvLink($this, ['1DocDocDocDocDoc0'])->assertCreated();
        drvSettings($this, ['enabled' => false])->assertOk();
        $this->actingAs(Api::user($this->t['member']));
        $this->getJson(Api::url($this->ws, 'tasks/'.$this->task.'/files'))->assertJsonCount(1, 'drive_links')->assertJsonPath('meta.drive.enabled', false);
        drvLink($this, ['1AbCdEfGhIjKlMnOp'])->assertForbidden()->assertJsonPath('code', 'drive_disabled');
        drvSettings($this, ['enabled' => true])->assertOk();
        $this->drive->available = false;
        drvLink($this, ['1AbCdEfGhIjKlMnOp'])->assertStatus(503);
        $id = $this->getJson(Api::url($this->ws, 'tasks/'.$this->task.'/files'))->json('drive_links.0.id');
        $this->deleteJson(Api::url($this->ws, "drive-links/{$id}"))->assertOk();
    });

    it('records the link on the task\'s timeline', function () {
        drvLink($this, ['1DocDocDocDocDoc0'])->assertCreated();
        $kinds = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('activities')->where('task_id', $this->task)->pluck('kind')->all());
        expect($kinds)->toContain('file_attached');
    });

    it('only accepts https Drive links and Google icon URLs (unit)', function () {
        expect(DriveLinks::onHost('https://docs.google.com/document/d/1/edit', DriveLinks::LINK_HOSTS))->toBeTrue()
            ->and(DriveLinks::onHost('https://DRIVE.google.com/drive/folders/1', DriveLinks::LINK_HOSTS))->toBeTrue()
            ->and(DriveLinks::onHost('https://docs.google.com/x"onmouseover=1', DriveLinks::LINK_HOSTS))->toBeFalse()
            ->and(DriveLinks::onHost('https://docs.google.com\\@evil.example/', DriveLinks::LINK_HOSTS))->toBeFalse();
        expect(fn () => DriveLinks::safe(new CloudDriveItem('1x', 'file', '   ', 'x/y', null, 'https://docs.google.com/d')))->toThrow(Exception::class);
    });
});

describe('disconnecting and forgetting the grant', function () {
    beforeEach(function () {
        drvSettings($this, ['enabled' => true])->assertOk();
        drvConnect($this, $this->t['member']);
    });

    it('stops at once, comes back with the Undo, and is revoked at Google only after the Undo window', function () {
        Queue::fake();
        $token = $this->deleteJson(Api::url($this->ws, 'me/drive'))->assertOk()->assertJsonPath('data.connected', false)->json('undo_token');
        Queue::assertPushed(FinishCloudDriveDisconnect::class);
        $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertStatus(409);
        $this->postJson("/api/v1/undo/{$token}")->assertSuccessful();
        $this->postJson(Api::url($this->ws, 'me/drive/picker'))->assertOk();

        $this->deleteJson(Api::url($this->ws, 'me/drive'))->assertOk();
        $id = (string) DB::table('oauth_connections')->value('id');
        app(CloudDriveConnections::class)->finishDisconnect($id); // too early: kept for the Undo
        expect(DB::table('oauth_connections')->count())->toBe(1)->and($this->drive->revoked)->toBe([]);
        $this->travel(2)->minutes();
        app(CloudDriveConnections::class)->finishDisconnect($id);
        expect(DB::table('oauth_connections')->count())->toBe(0)->and($this->drive->revoked)->toHaveCount(1);
        $this->deleteJson(Api::url($this->ws, 'me/drive'))->assertNotFound();
    });

    it('forgets the grant on erasure and when the last membership ends — not while another remains', function () {
        drvConnect($this, $this->t['member2']);
        event(new MemberLeft($this->ws['id'], $this->t['member'], 1));
        expect(DB::table('oauth_connections')->where('sub', $this->t['member'])->count())->toBe(1);
        event(new MemberLeft($this->ws['id'], $this->t['member'], 0));
        expect(DB::table('oauth_connections')->where('sub', $this->t['member'])->count())->toBe(0);
        event(new AccountErased($this->t['member2'], null, null));
        expect(DB::table('oauth_connections')->count())->toBe(0)->and($this->drive->revoked)->toHaveCount(2);
    });

    it('forgets the grant when a member is removed from their only workspace', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $this->deleteJson(Api::url($this->ws, "members/{$this->t['member']}"), ['tasks' => 'unassign'])->assertSuccessful();
        expect(DB::table('oauth_connections')->where('sub', $this->t['member'])->count())->toBe(0);
    });

    it('exports the connection without any token', function () {
        $export = app(CloudDriveData::class)->for($this->t['member']);
        expect($export['connections'])->toHaveCount(1)->and(json_encode($export))->not->toContain('refresh')->not->toContain('sealed');
    });
});

describe('the content security policy (Picker origins only when needed)', function () {
    it('adds Google\'s origins only with the live driver and only on workspace pages', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $plain = $this->get('/w/'.$this->ws['slug'].'/settings/trash')->headers->get('Content-Security-Policy');
        expect($plain)->not->toContain('google')->toContain("frame-src 'none'");

        config(['venttask.drivers.cloud_drive' => 'google']);
        $live = (string) $this->get('/w/'.$this->ws['slug'].'/settings/trash')->headers->get('Content-Security-Policy');
        expect($live)->toContain('script-src \'self\' https://apis.google.com')->toContain('frame-src https://docs.google.com https://drive.google.com')
            ->not->toContain("frame-src 'none'");
        $elsewhere = (string) $this->get('/workspaces/new')->headers->get('Content-Security-Policy');
        expect($elsewhere)->not->toContain('google');
    });
});
