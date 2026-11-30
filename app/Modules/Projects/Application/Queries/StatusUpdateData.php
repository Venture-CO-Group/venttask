<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use App\Modules\Platform\Domain\RichText;
use Illuminate\Database\ConnectionInterface;

/**
 * spec 18 (H33), final M6 review (S2): the project status updates the person wrote, as plain text,
 * for the personal data export (the table keeps only the rich-text body).
 */
final class StatusUpdateData implements PersonalDataSource
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function section(): string
    {
        return 'status_updates';
    }

    public function for(string $sub): array
    {
        return array_map(function (object $r): array {
            $doc = json_decode((string) $r->body, true);

            return [
                'id' => trim((string) $r->id), 'project_id' => trim((string) $r->project_id), 'status' => (string) $r->status,
                'text' => is_array($doc) ? RichText::clean($doc, null, true)->text : '',
                'created_at' => (string) $r->created_at, 'edited' => $r->edited_at !== null,
            ];
        }, $this->db->select('select id, project_id, status, body, created_at, edited_at from project_status_updates where author_sub = ? and deleted_at is null order by created_at', [$sub]));
    }
}
