<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tenancy\Application\Queries\PublicBoardSwitch;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;

/**
 * M7.9 (Figma 167:26634, dev notes 1–3): the share dialog's state for the project admin — whether a
 * public link is possible here (not for a private project; not while the workspace's switch is off)
 * and the live link, shown again from its sealed copy (ADR-0017). 404 for who does not see the
 * project, 403 for who sees it but does not manage it — before anything else is read.
 */
final class PublicBoardLinks
{
    public const DEFAULT_OPTIONS = ['show_assignees' => false, 'show_due' => true, 'show_labels' => true];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly ProjectNames $names,
        private readonly PublicBoardSwitch $switch,
    ) {}

    public function requireManager(WorkspaceContext $context, string $projectId): void
    {
        $role = $this->projects->roleFor($context, $projectId, ignoreArchive: true);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canManage()) {
            throw new Forbidden;
        }
    }

    /**
     * A link that is live but cannot open now (private, archived or switched off — it answers 404 and
     * would work again once that changes) is still returned, flagged `dormant`, so its admin can turn it
     * off for good (review).
     *
     * @return array{available: bool, reason: 'private'|'archived'|'workspace_disabled'|null, link: array{url: string, options: array{show_assignees: bool, show_due: bool, show_labels: bool}, version: int, created_at: string, dormant: bool}|null}
     */
    public function state(WorkspaceContext $context, string $projectId): array
    {
        $this->requireManager($context, $projectId);
        $reason = $this->reason($context, $projectId);
        $row = $this->live($projectId);

        return ['available' => $reason === null, 'reason' => $reason, 'link' => $row === null ? null : [...self::link($row), 'dormant' => $reason !== null]];
    }

    /** @return 'private'|'archived'|'workspace_disabled'|null why no public link may be made or opened here */
    public function reason(WorkspaceContext $context, string $projectId): ?string
    {
        if (! array_key_exists($projectId, $this->names->shareable([$projectId]))) {
            return 'private';
        }
        if ($this->projects->isArchived($projectId)) {
            return 'archived';
        }

        return $this->switch->enabled((string) $context->workspaceId) ? null : 'workspace_disabled';
    }

    public function live(string $projectId): ?object
    {
        return $this->db->table('public_board_links')->where('project_id', $projectId)->whereNull('revoked_at')->first();
    }

    /**
     * The link as the dialog shows it — never its id, hash or who made it.
     *
     * @return array{url: string, options: array{show_assignees: bool, show_due: bool, show_labels: bool}, version: int, created_at: string}
     */
    public static function link(object $row): array
    {
        return [
            'url' => url('/b/'.Crypt::decryptString((string) $row->token_encrypted)),
            'options' => self::options((string) $row->options),
            'version' => (int) $row->version,
            'created_at' => (new \DateTimeImmutable((string) $row->created_at))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM),
        ];
    }

    /** @return array{show_assignees: bool, show_due: bool, show_labels: bool} the allowlisted options (anything else in the column is ignored) */
    public static function options(string $json): array
    {
        $stored = (array) json_decode($json, true);
        $options = [];
        foreach (self::DEFAULT_OPTIONS as $key => $default) {
            $options[$key] = is_bool($stored[$key] ?? null) ? $stored[$key] : $default;
        }

        return $options;
    }
}
