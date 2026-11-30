<?php

declare(strict_types=1);

use App\Modules\Accounts\Application\Actions\EraseAccount;
use App\Modules\Accounts\Application\Queries\OutOfOffice;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.1 out of office (Figma 135:16380): the person's own, in every workspace; calendar days in their
 * own time zone, over by itself. Teammates see it in the pickers (the warning), notifications go to
 * the Inbox only, the digest pauses.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-12-22 10:00:00 UTC'));
    $this->t = Api::team();
    $this->me = $this->t['member'];
    $this->actingAs(Api::user($this->me));
});

describe('out of office — M6.1', function () {
    it('is set, shown and switched off by its owner, with the person who covers', function () {
        $this->putJson('/api/v1/me/out-of-office', ['starts_on' => '2026-12-22', 'ends_on' => '2027-01-04', 'message' => 'On holiday', 'delegate_sub' => $this->t['member2']])
            ->assertOk()
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.delegate', ['sub' => $this->t['member2'], 'name' => 'Test '.$this->t['member2']])
            ->assertJsonPath('data.pause_digest', true)->assertJsonPath('data.inbox_only', true);

        $this->getJson('/api/v1/me/out-of-office')->assertOk()->assertJsonPath('data.ends_on', '2027-01-04');
        $this->deleteJson('/api/v1/me/out-of-office')->assertOk();
        $this->getJson('/api/v1/me/out-of-office')->assertOk()->assertJsonPath('data', null);
    });

    it('never names a stranger as the person who covers, nor oneself', function () {
        $stranger = Api::team('Beta')['member'];

        $this->putJson('/api/v1/me/out-of-office', ['starts_on' => '2026-12-22', 'ends_on' => '2026-12-23', 'delegate_sub' => $stranger])->assertStatus(422)->assertJsonStructure(['errors' => ['delegate_sub']]);
        $this->putJson('/api/v1/me/out-of-office', ['starts_on' => '2026-12-22', 'ends_on' => '2026-12-23', 'delegate_sub' => $this->me])->assertStatus(422);
        $this->putJson('/api/v1/me/out-of-office', ['starts_on' => '2026-12-23', 'ends_on' => '2026-12-22'])->assertStatus(422)->assertJsonStructure(['errors' => ['ends_on']]);
        expect(DB::table('user_out_of_office')->where('sub', $this->me)->exists())->toBeFalse();
    });

    it('tells the assignee picker who is away until when and who covers', function () {
        $this->putJson('/api/v1/me/out-of-office', ['starts_on' => '2026-12-22', 'ends_on' => '2027-01-04', 'delegate_sub' => $this->t['member2']])->assertOk();

        $this->actingAs(Api::user($this->t['owner']));
        $members = collect($this->getJson(Api::url($this->t['ws'], 'members'))->assertOk()->json('data'))->keyBy('sub');
        expect($members[$this->me]['away'])->toBe(['until' => '2027-01-04', 'message' => null, 'delegate' => ['sub' => $this->t['member2'], 'name' => 'Test '.$this->t['member2']]])
            ->and($members[$this->t['owner']]['away'])->toBeNull();
    });

    it('counts the days in the person\'s own time zone and ends by itself', function (string $zone, string $at, bool $away) {
        DB::table('user_profiles')->where('sub', $this->me)->update(['timezone' => $zone]);
        DB::table('user_out_of_office')->insert(['sub' => $this->me, 'starts_on' => '2026-12-22', 'ends_on' => '2026-12-23', 'created_at' => now(), 'updated_at' => now()]);

        expect(app(OutOfOffice::class)->activeFor([$this->me], new DateTimeImmutable($at)) !== [])->toBe($away);
    })->with([
        'Budapest, the evening before (already the 22nd there)' => ['Europe/Budapest', '2026-12-21 23:30:00 UTC', true],
        'UTC, the evening before' => ['UTC', '2026-12-21 23:30:00 UTC', false],
        'Mexico City, the last evening (still the 23rd there)' => ['America/Mexico_City', '2026-12-24 03:00:00 UTC', true],
        'UTC, the day after' => ['UTC', '2026-12-24 03:00:00 UTC', false],
    ]);

    it('shows my own away mark in the shell', function () {
        $this->putJson('/api/v1/me/out-of-office', ['starts_on' => '2026-12-22', 'ends_on' => '2026-12-24'])->assertOk();

        $this->get('/w/'.$this->t['ws']['slug'])->assertInertia(fn ($page) => $page->where('shell.user.away.until', '2026-12-24')->where('shell.user.email', $this->me.'@example.test'));
    });

    it('is forgotten with the account (spec 18), and nobody stays covered by it', function () {
        $this->putJson('/api/v1/me/out-of-office', ['starts_on' => '2026-12-22', 'ends_on' => '2026-12-24', 'delegate_sub' => $this->t['member2']])->assertOk();
        app(EraseAccount::class)->handle($this->t['member2']);

        expect(DB::table('user_out_of_office')->where('sub', $this->me)->value('delegate_sub'))->toBeNull();
    });
});
