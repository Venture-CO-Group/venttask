<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tasks\Domain\Events\AutomationNoticed;
use App\Modules\Tasks\Domain\Events\AutomationPaused;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.8 (ADR-0022, Figma 175:27665): automation lines in the Inbox —
 *  - `automation_paused`: a rule paused itself (loop protection, lost access); a project line that
 *    opens the project's automations, shown only while the reader sees the project;
 *  - `automation_notice`: a rule's "Notify" action, a line about the task from the rule's creator
 *    (Notify drops whoever cannot see the task).
 */
final class NotifyOnAutomation
{
    public const ACTOR = 'system:automations';

    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly Notify $notify,
        private readonly TaskFacts $facts,
    ) {}

    public function paused(AutomationPaused $event): void
    {
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner'), function () use ($event): void {
                $this->notify->people($event->eventId, $event->workspaceId, 'automation_paused', null, self::ACTOR, $event->recipients, [$event->projectId], [
                    'project_id' => $event->projectId, 'rule' => $event->ruleName, 'rule_id' => $event->ruleId, 'reason' => $event->reason,
                ]);
            });
        });
    }

    public function noticed(AutomationNoticed $event): void
    {
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner'), function () use ($event): void {
                $task = $this->facts->of($event->taskId);
                if ($task === null) {
                    return;
                }
                $this->notify->people($event->eventId, $event->workspaceId, 'automation_notice', $event->taskId, $event->actorSub, $event->recipients, $task['project_ids'], [
                    'rule' => $event->ruleName, 'title' => $task['title'],
                ]);
            });
        });
    }
}
