<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use LogicException;

final class OutboxRequiresTransaction extends LogicException
{
    public function __construct()
    {
        parent::__construct('Outbox::record() must run inside the transaction of the domain change.');
    }
}
