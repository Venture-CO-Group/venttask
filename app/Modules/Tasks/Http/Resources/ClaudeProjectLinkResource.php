<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Resources;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * M7.14: the /v1 shape of a Claude project link. Who linked it is not part of it (the chip names no
 * person). Additive only from here on (/v1 rule).
 */
final class ClaudeProjectLinkResource
{
    /** @return array{id: string, subject_type: string, subject_id: string, url: string, label: string|null, created_at: string, updated_at: string} */
    public static function of(object $row): array
    {
        $project = $row->project_id !== null ? trim((string) $row->project_id) : null;

        return [
            'id' => trim((string) $row->id),
            'subject_type' => $project !== null ? 'project' : 'task',
            'subject_id' => $project ?? trim((string) $row->task_id),
            'url' => (string) $row->url,
            'label' => $row->label !== null ? (string) $row->label : null,
            'created_at' => Carbon::parse((string) $row->created_at)->utc()->format(DateTimeInterface::ATOM),
            'updated_at' => Carbon::parse((string) $row->updated_at)->utc()->format(DateTimeInterface::ATOM),
        ];
    }
}
