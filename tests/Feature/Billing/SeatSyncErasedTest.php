<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Billing\Application\Jobs\SyncSeatQuantityJob;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Tenancy\Application\Actions\ForgetErasedMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Api;
use Tests\Support\Tenancy;

/*
 * An erased account leaves a workspace through ForgetErasedMember — no MemberLeft, so the seat count would
 * never hear of it. ForgetErasedMember reads memberships on the owner connection, which cannot see a test
 * transaction: like AccountErasureTest, this one commits its rows and removes what it added.
 */
it('queues a seat sync when an erased account leaves a workspace that has a ventPay subscription', function () {
    Queue::fake();
    config(['venttask.drivers.billing' => 'ventpay']);
    app()->forgetInstance(Billing::class);
    $t = Api::team();
    $wid = $t['ws']['id'];
    $gone = Tenancy::sub();
    $owner = DB::connection('pgsql_owner');
    $owner->table('workspace_members')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'sub' => $gone, 'role' => 'member', 'created_at' => now(), 'updated_at' => now()]);
    $owner->table('subscriptions_mirror')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $wid, 'customer_ref' => 'venttask:ws_'.$wid, 'subscription_id' => '0f4b5c6d-1a2b-4c3d-8e9f-a0b1c2d3e4f5', 'created_at' => now(), 'updated_at' => now()]);

    try {
        app(ForgetErasedMember::class)->handle(new AccountErased($gone));

        expect($owner->table('workspace_members')->where('sub', $gone)->exists())->toBeFalse();
        Queue::assertPushed(SyncSeatQuantityJob::class, fn (SyncSeatQuantityJob $job) => $job->workspaceId === $wid);
    } finally {
        $owner->table('subscriptions_mirror')->where('workspace_id', $wid)->delete();
        $owner->table('workspace_members')->where('sub', $gone)->delete();
    }
});
