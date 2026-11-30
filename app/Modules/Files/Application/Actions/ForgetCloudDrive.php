<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Tenancy\Domain\Events\MemberLeft;

/**
 * M6.8 G1 (spec 18, H33): a person's Google grant goes — revoked at Google and deleted — when their
 * account is erased, and when their last workspace membership here ends (ventSSO or Members). Links
 * they made stay on the tasks (workspace content, like their comments).
 */
final class ForgetCloudDrive
{
    public function __construct(private readonly CloudDriveConnections $connections) {}

    public function erased(AccountErased $event): void
    {
        $this->connections->forget($event->sub);
    }

    public function left(MemberLeft $event): void
    {
        if ($event->remaining === 0) {
            $this->connections->forget($event->sub);
        }
    }
}
