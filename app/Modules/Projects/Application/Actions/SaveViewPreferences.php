<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Filter, sort, group, collapsed sections and board scroll — per person and per project (M1.2).
 * A personal setting: not audited (it changes nobody's data), anyone who sees the project may save it.
 * M6.3: the board's swimlanes and card appearance (`lanes`, `card`) live in the `board` column; the
 * client still sends and reads one document. M7.4: the Table layout (`columns`, `widths`) in the `table`
 * column; its then-by sort levels (`sort_then`) beside `sort` in the preferences.
 */
final class SaveViewPreferences
{
    /** Keys kept in view_preferences.board (M6.3 N1, N2). */
    public const BOARD_KEYS = ['lanes', 'card'];

    /** M7.4: keys kept in view_preferences.table (8 KB) — 60 columns with their widths fit. */
    public const TABLE_KEYS = ['columns', 'widths'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
    ) {}

    /**
     * @param  array<string, mixed>  $preferences  validated ViewPreferencesRequest
     * @return array<string, mixed>
     */
    public function handle(WorkspaceContext $context, string $projectId, array $preferences): array
    {
        if ($this->access->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }

        // A null card (back to the project's default) is not kept.
        $preferences = array_filter($preferences, fn (mixed $v, string $k): bool => ! ($k === 'card' && $v === null), ARRAY_FILTER_USE_BOTH);
        $board = array_intersect_key($preferences, array_flip(self::BOARD_KEYS));
        // M7.4: the Table layout (columns, widths) in its own column; widths stay an object even when empty.
        $table = array_intersect_key($preferences, array_flip(self::TABLE_KEYS));
        if (isset($table['widths'])) {
            $table['widths'] = (object) $table['widths'];
        }
        $rest = array_diff_key($preferences, $board, $table);
        $this->db->statement(
            'insert into view_preferences (id, workspace_id, project_id, sub, preferences, board, "table", created_at, updated_at)
             values (?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::jsonb, now(), now())
             on conflict (project_id, sub) do update set preferences = excluded.preferences, board = excluded.board, "table" = excluded."table", updated_at = now()',
            [
                (string) Str::ulid(), $context->workspaceId, $projectId, $context->sub,
                json_encode((object) $rest, JSON_THROW_ON_ERROR),
                $board === [] ? null : json_encode($board, JSON_THROW_ON_ERROR),
                $table === [] ? null : json_encode($table, JSON_THROW_ON_ERROR),
            ],
        );

        return $preferences;
    }

    /** @return array<string, mixed> the saved preferences, or {} */
    public function get(WorkspaceContext $context, string $projectId): array
    {
        if ($this->access->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }
        $row = $this->db->table('view_preferences')->where('project_id', $projectId)->where('sub', $context->sub)->first(['preferences', 'board', 'table']);
        $data = is_string($row?->preferences) ? json_decode($row->preferences, true) : null;
        $board = is_string($row?->board) ? json_decode($row->board, true) : null;
        $table = is_string($row?->table) ? json_decode($row->table, true) : null;

        // A row saved before M6.3 may still hold `card` in preferences; the board column wins.
        return [...(is_array($data) ? $data : []), ...(is_array($board) ? $board : []), ...(is_array($table) ? $table : [])];
    }
}
