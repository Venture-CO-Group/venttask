<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Tenancy\Application\Queries\HasMemberships;
use Illuminate\Support\Facades\DB;

/**
 * spec 18 (H33): ventSSO erased the account. Here, with the app role only (M5 security review B1:
 * the web container has no owner credentials): the name and address leave the profile at once, open
 * sessions end on their next request, and the erasure is queued for accounts:erase-pending (owner
 * role, scheduler), which clears the person's rows in every workspace. Idempotent.
 *
 * M6.13 review B1: a person ventSSO mirrored into a workspace (organization.member.* webhooks)
 * may never have signed in — no profile, yet a membership with assignments, follows, mentions.
 * The erasure is queued for them too; only someone with no row here at all (no profile, no
 * membership, no guest mark) is skipped, and only the profile update waits for a profile.
 */
final class EraseAccount
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly HasMemberships $memberships,
    ) {}

    /** @param  string  $actor  who asks: ventSSO's webhook, or the nightly reconcile (review S3) */
    public function handle(string $sub, string $actor = 'system:ventsso'): void
    {
        DB::transaction(function () use ($sub, $actor): void {
            $profile = DB::table('user_profiles')->where('sub', $sub)->first(['email', 'name']);
            // The memberships through the owner's SECURITY DEFINER lookup (the app role sees no workspace here).
            $known = $profile !== null
                || DB::table('account_org_guests')->where('sub', $sub)->exists()
                || $this->memberships->handle($sub);
            if (! $known) {
                return; // M6.13 (H19): nothing of theirs is here — nothing to queue, nothing to record.
            }
            DB::table('account_erasures')->insertOrIgnore([
                'sub' => $sub, 'email' => $profile?->email, 'name' => $profile?->name, 'requested_at' => now(),
            ]);
            DB::table('user_profiles')->where('sub', $sub)->update([
                'name' => null, 'email' => null, 'ui_prefs' => '{}', 'last_workspace_id' => null,
                'timezone' => 'UTC', 'week_start' => null, 'erased_at' => now(), 'updated_at' => now(),
                'display_name' => null, 'job_title' => null, 'department' => null, 'photo_url' => null, 'bio' => null,
                // M6.13 (H19, H42): the organisations seen at sign-in and ventSSO's time zone / language.
                'sso_organizations' => null, 'sso_organizations_at' => null, 'sso_locale' => null, 'sso_timezone' => null,
            ]);
            DB::table('account_org_guests')->where('sub', $sub)->delete();
            // M6.1: the out-of-office message is personal; nobody is "covered by" an erased account.
            DB::table('user_out_of_office')->where('sub', $sub)->delete();
            DB::table('user_out_of_office')->where('delegate_sub', $sub)->update(['delegate_sub' => null]);
            $this->audit->record('account.erased', null, 'account', $sub, null, null, $actor);
        });
    }
}
