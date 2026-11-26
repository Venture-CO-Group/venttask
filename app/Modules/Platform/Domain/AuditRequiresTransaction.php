<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use LogicException;

final class AuditRequiresTransaction extends LogicException
{
    public function __construct()
    {
        parent::__construct('AuditLog::record() must run inside the transaction of the audited change.');
    }
}
