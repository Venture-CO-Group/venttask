<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;
use Venture\SecurityEvents\Catalog\Action;
use Venture\SecurityEvents\SecurityEvent;
use Venture\SecurityEvents\Testing\SecurityEventsContract;

uses(DatabaseTransactions::class);

// On in these tests (in a real environment: once VENTSEC_INGEST_URL is set, H37).
beforeEach(fn () => config(['security-events.enabled' => true]));

/*
 * M5.7 (spec 18): the audit trail's security-relevant lines go on to ventSec as VSES events, in the
 * same transaction — ids, role names and counts, never a title, a name or an address.
 */
it('meets the VSES contract for every venttask action', fn () => SecurityEventsContract::assert('venttask'));

it('forwards a role change with the new and the previous role, by whom, about whom', function () {
    $t = Api::team();
    SecurityEvent::fake();
    $this->actingAs(Api::user($t['owner']));
    $this->patchJson(Api::url($t['ws'], "members/{$t['member']}"), ['role' => 'admin'])->assertSuccessful();

    SecurityEvent::assertRecorded(Action::VenttaskMemberRoleChanged, function (array $event) use ($t): bool {
        return $event['context'] == ['role' => 'admin', 'previous_role' => 'member']
            && ($event['actor']['sub'] ?? null) === $t['owner']
            && $event['target']['id'] === $t['member'];
    });
});

it('forwards a personal data export, and nothing of its content', function () {
    SecurityEvent::fake();
    $t = Api::team();
    $this->actingAs(Api::user($t['member']));
    $this->get('/me/export')->assertOk();

    SecurityEvent::assertRecorded(Action::VenttaskPersonalDataExported);
});

it('forwards nothing for an everyday change such as planning My Day', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['member']));
    SecurityEvent::fake();
    $task = $this->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'Daily'], Api::key())->assertCreated()->json('data.id');
    $this->putJson(Api::url($t['ws'], "tasks/{$task}/my-day"), ['date' => now()->toDateString()])->assertSuccessful();

    SecurityEvent::assertNothingRecorded();
});
