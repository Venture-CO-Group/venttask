<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * Spec 15.2 / 18: a deleted comment keeps its place ("deleted") but not its words — after 30 days
 * its body, its reactions and mentions are gone for good. One workspace at a time, in its scope.
 */
final class PurgeDeletedComments
{
    public const ACTOR = 'system:comments';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
    ) {}

    /** @return list<string> workspaces that have deleted comments with a body older than the cutoff */
    public static function workspacesDue(ConnectionInterface $owner, DateTimeInterface $cutoff): array
    {
        return $owner->table('comments')->whereNotNull('deleted_at')->where('deleted_at', '<', $cutoff)->whereNotNull('body')
            ->distinct()->pluck('workspace_id')->map(fn ($id): string => (string) $id)->all();
    }

    public function workspace(string $workspaceId, DateTimeInterface $cutoff): int
    {
        return $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $workspaceId, 'owner'), function () use ($cutoff): int {
            $ids = $this->db->table('comments')->whereNotNull('deleted_at')->where('deleted_at', '<', $cutoff)->whereNotNull('body')->pluck('id')->all();
            if ($ids === []) {
                return 0;
            }
            $this->db->table('comment_reactions')->whereIn('comment_id', $ids)->delete();
            $this->db->table('mentions')->whereIn('comment_id', $ids)->delete();

            return $this->db->table('comments')->whereIn('id', $ids)->update(['body' => null, 'body_text' => null]);
        });
    }
}
