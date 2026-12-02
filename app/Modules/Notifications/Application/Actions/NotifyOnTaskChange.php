<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tasks\Domain\Contracts\Followers;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * spec 10: "assigned to me" (the new assignee), "followed task completed / reopened / rescheduled"
 * (its followers); M6.2 T3: an approval's decision (its requester). From the outbox, once per event.
 */
final class NotifyOnTaskChange
{
    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly TaskFacts $facts,
        private readonly Followers $followers,
        private readonly Notify $notify,
    ) {}

    public function handle(TaskChanged $event): void
    {
        $watched = array_intersect($event->fields, ['assignee_sub', 'assignees', 'completed', 'due_on', 'due_at']);
        $decided = $event->kind === 'approval' && is_string($event->values['approval_status'] ?? null);
        $askedAgain = $event->kind === 'approval_asked';
        if (! $decided && ! $askedAgain && ($watched === [] || ! in_array($event->kind, ['created', 'updated'], true))) {
            return;
        }
        $this->processed->once('notifications', $event->eventId, function () use ($event, $decided, $askedAgain): void {
            $this->scope->run(WorkspaceContext::scoped($event->actorSub, $event->workspaceId, 'member'), function () use ($event, $decided, $askedAgain): void {
                $task = $this->facts->of($event->taskId);
                if ($task === null || $task['deleted']) {
                    return;
                }
                $send = fn (string $kind, array $to, array $data = []) => $this->notify->people(
                    $event->eventId, $event->workspaceId, $kind, $event->taskId, $event->actorSub, $to, $task['project_ids'], ['title' => $task['title'], ...$data],
                );
                $values = $event->values;
                if ($decided) {
                    // T3: the requester (who asked for the approval) hears the decision.
                    $send('approval_'.$values['approval_status'], [$task['created_by']]);

                    return;
                }
                // M7.2a (Figma 182:28746): "… with Bence and 2 others" — the others on it, per recipient.
                $assigned = function (array $to, array $all) use ($send): void {
                    foreach ($to as $sub) {
                        $others = array_values(array_filter($all, fn (string $s): bool => $s !== $sub));
                        $send('assigned', [$sub], $others === [] ? [] : ['with_sub' => $others[0], 'with_others' => count($others) - 1]);
                    }
                };
                if ($askedAgain) {
                    // M6.10 "Ask again": those asked hear it as when it was first assigned to them.
                    $assigned($task['assignees'], $task['assignees']);

                    return;
                }
                // Those this change assigned it to (ADR-0027: only the newly added) — a later
                // reassignment has its own event. An event written before M7.2a names the primary only.
                if (is_array($values['assignees_added'] ?? null)) {
                    $assigned(array_values(array_map('strval', $values['assignees_added'])), array_values(array_map('strval', (array) ($values['assignees'] ?? []))));
                } elseif (is_string($values['assignee_sub'] ?? null)) {
                    $assigned([$values['assignee_sub']], $task['assignees']);
                }
                if ($event->kind === 'updated') {
                    $followers = $this->followers->of($event->taskId);
                    if (array_key_exists('completed', $values)) {
                        $send($values['completed'] ? 'completed' : 'reopened', $followers);
                    }
                    if (array_key_exists('due_on', $values) || array_key_exists('due_at', $values)) {
                        $send('due_changed', $followers, ['due_on' => $values['due_on'] ?? null, 'due_at' => $values['due_at'] ?? null]);
                    }
                }
            });
        });
    }
}
