<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Localization\Application\Queries\ParseQuickAdd;
use App\Modules\Localization\Domain\QuickAddResult;
use App\Modules\Projects\Application\Queries\ListProjects;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Application\Queries\UserClock;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Quick add (spec 6, UI/UX 5.2): one line → a task. Recognised words become fields (due date,
 * #project, @person, ! priority); by default the task is mine, private, and in today's My Day
 * (unless the line gave it a due date). A #project counts only where the person may add tasks.
 */
final class QuickAddTask
{
    public function __construct(
        private readonly ParseQuickAdd $parser,
        private readonly ListProjects $projects,
        private readonly ProjectAccess $access,
        private readonly ProjectSections $sections,
        private readonly WorkspaceMembers $members,
        private readonly UserClock $clock,
        private readonly CreateTask $create,
        private readonly PlanMyDay $myDay,
        private readonly ConnectionInterface $db,
    ) {}

    /** @param  list<string>  $literal */
    public function parse(WorkspaceContext $context, string $text, string $locale, array $literal = []): QuickAddResult
    {
        // Every project the person may add to is a candidate (up to 1 000 — the same cap as a board page).
        $projects = $this->projects->handle($context, 1000)->items();
        $roles = $this->access->rolesFor($context, array_map(fn ($p): string => (string) $p->id, $projects));
        $candidates = [];
        foreach ($projects as $p) {
            if ($roles[(string) $p->id]?->canEditTasks() ?? false) {
                $candidates[(string) $p->id] = (string) $p->name;
            }
        }
        $people = [];
        foreach ($this->members->handle($context) as $m) {
            $people[$m['sub']] = $m['name'];
        }

        return $this->parser->handle(
            $text, $locale, $this->clock->today($context->sub), $this->clock->weekStart($context->sub, $locale), $candidates, $people, $literal,
        );
    }

    /** @param  list<string>  $literal */
    public function handle(WorkspaceContext $context, string $text, string $locale, array $literal = []): Task
    {
        $parsed = $this->parse($context, $text, $locale, $literal);
        if ($parsed->title === '') {
            // A translation key, like every message the UI shows (rule 5).
            throw ValidationException::withMessages(['text' => 'errors.quick_add_needs_title']);
        }

        $projectId = $parsed->value('project');
        $due = $parsed->value('due');

        return $this->db->transaction(function () use ($context, $parsed, $projectId, $due): Task {
            $task = $this->create->handle($context, [
                'title' => mb_substr($parsed->title, 0, 500),
                'project_id' => $projectId,
                'section_id' => $projectId === null ? null : ($this->sections->ofProject($projectId)[0]['id'] ?? null),
                'assignee_sub' => $parsed->value('assignee') ?? $context->sub,
                'priority' => $parsed->value('priority') ?? 'none',
                'start_on' => $parsed->rangeStart(), // M6.2 T4: "Mar 3–7"
                'due_on' => $due,
            ]);
            if ($due === null) {
                $this->myDay->plan($context, $task->id);
            }

            return $task;
        });
    }
}
