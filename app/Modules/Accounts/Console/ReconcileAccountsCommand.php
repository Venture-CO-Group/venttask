<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Application\Actions\EraseAccount;
use App\Modules\Accounts\Domain\Contracts\SsoAccountCheck;
use App\Modules\Accounts\Domain\Models\UserProfile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * M6.13 (H19): nightly, every account not yet erased is asked of ventSSO; one ventSSO no longer has
 * (404) is erased as if the `user.deleted` webhook had arrived (EraseAccount queues it,
 * accounts:erase-pending carries it out). No answer: nothing happens. The Null check (flag off)
 * answers nothing, so this is a no-op until VENTSSO_RECONCILE_LIVE is switched on by a human.
 */
final class ReconcileAccountsCommand extends Command
{
    protected $signature = 'accounts:reconcile';

    protected $description = 'Erase the accounts ventSSO no longer knows (a missed user.deleted webhook)';

    /**
     * More "gone" answers than this in one night is not a wave of deletions but a fault (a wrong
     * base URL also answers 404): then nobody is erased and it is logged for a human.
     */
    public const MAX_PER_RUN = 25;

    public function handle(SsoAccountCheck $check, EraseAccount $erase): int
    {
        $gone = [];
        UserProfile::query()->whereNull('erased_at')->orderBy('sub')->select('sub')
            ->chunk(200, function ($profiles) use ($check, &$gone): void {
                foreach ($profiles as $profile) {
                    if ($check->exists($profile->sub) === false) {
                        $gone[] = $profile->sub;
                    }
                }
            });
        if (count($gone) > self::MAX_PER_RUN) {
            Log::error('identity.reconcile_refused', ['event' => 'identity.reconcile_refused', 'count' => count($gone)]);
            $this->error('refused: '.count($gone).' accounts reported gone (more than '.self::MAX_PER_RUN.')');

            return self::FAILURE;
        }
        foreach ($gone as $sub) {
            $erase->handle($sub);
        }
        $this->line('erased: '.count($gone));

        return self::SUCCESS;
    }
}
