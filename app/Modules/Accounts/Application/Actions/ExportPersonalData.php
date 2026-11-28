<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Application\Queries\PersonalDataExport;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33): the right of access — the export, with its audit line (and ventSec event, M5.7). */
final class ExportPersonalData
{
    public function __construct(private readonly PersonalDataExport $export, private readonly AuditLog $audit) {}

    /** @return array<string, mixed> */
    public function handle(string $sub): array
    {
        DB::transaction(fn () => $this->audit->record('personal_data.exported', null, 'account', $sub));

        return $this->export->for($sub);
    }
}
