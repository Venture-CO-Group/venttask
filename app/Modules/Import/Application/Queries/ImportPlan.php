<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Queries;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Import\Domain\Model\ImportedProject;
use App\Modules\Import\Domain\Model\ImportedTask;
use App\Modules\Import\Domain\Model\Source;
use App\Modules\Import\Infrastructure\Readers\Formats;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Steps 3–4 of the wizard (Figma 118:8610, 118:9026): who is who, which column becomes which
 * field, and what the options would import. People are matched to members by e-mail only — a
 * name is never enough (spec 11.2: nobody is invited, nobody is guessed).
 */
final class ImportPlan
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly FileStorage $storage,
        private readonly WorkspaceMembers $members,
        private readonly AccountSettings $accounts,
    ) {}

    /**
     * Every ready file of the run, read.
     *
     * @return array<string, array{file: object, project: ImportedProject}>
     */
    public function projects(string $runId): array
    {
        $files = $this->db->table('import_sources')->where('run_id', $runId)->where('status', 'ready')->orderBy('position')->get();
        $out = [];
        foreach ($files as $file) {
            $source = new Source((string) $file->file_name, $this->storage->get((string) $file->file_key), ($file->external_id ?? null) !== null);
            $columns = $file->columns === null ? null : (array) json_decode((string) $file->columns, true); // [] is a choice too: none
            $out[(string) $file->id] = ['file' => $file, 'project' => Formats::named((string) $file->format)->read($source, $columns)];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function handle(WorkspaceContext $context, string $runId): array
    {
        $run = $this->db->table('import_runs')->where('id', $runId)->first() ?? throw new ResourceNotFound;
        $projects = $this->projects($runId);
        $members = $this->members->handle($context);
        $emails = [];
        foreach ($this->accounts->contacts(array_column($members, 'sub')) as $sub => $contact) {
            if ($contact['email'] !== null) {
                $emails[mb_strtolower($contact['email'])] = $sub;
            }
        }

        $people = [];
        foreach ($projects as ['project' => $project]) {
            $assigned = [];
            foreach ($project->tasks as $task) {
                foreach ($task->people() as $key) {
                    $assigned[$key] = ($assigned[$key] ?? 0) + 1;
                }
            }
            foreach ($project->people as $person) {
                $people[$person->key] ??= ['key' => $person->key, 'name' => $person->name, 'email' => $person->email, 'tasks' => 0, 'suggested' => $person->email !== null ? ($emails[$person->email] ?? null) : null];
                $people[$person->key]['tasks'] += $assigned[$person->key] ?? 0;
            }
        }
        usort($people, fn (array $a, array $b): int => [$b['tasks'], $a['name']] <=> [$a['tasks'], $b['name']]);

        $sixMonths = (new DateTimeImmutable)->modify('-6 months')->format('Y-m-d\TH:i:s\Z');
        $files = [];
        foreach ($projects as $fileId => ['file' => $file, 'project' => $project]) {
            $completed = array_filter($project->tasks, fn (ImportedTask $t): bool => $t->completed());
            $files[] = [
                'id' => $fileId,
                'name' => (string) $file->file_name,
                'project' => $project->name,
                'external_id' => $project->externalId,
                'counts' => $project->counts(),
                'completed' => ['all' => count($project->tasks), 'recent' => count($project->tasks) - count(array_filter($completed, fn (ImportedTask $t): bool => (string) $t->completedAt < $sixMonths)), 'open' => count($project->tasks) - count($completed)],
                'fields' => array_map(fn ($f): array => ['key' => $f->key, 'name' => $f->name, 'type' => $f->type, 'options' => count($f->options), 'inferred' => $f->inferred], $project->fields),
                'sections' => $project->sections,
                'tags' => array_values(array_unique(array_merge(...array_map(fn (ImportedTask $t): array => $t->tags, $project->tasks ?: [new ImportedTask('', '')])))),
                'milestones' => count(array_filter($project->tasks, fn (ImportedTask $t): bool => $t->milestone)),
                'warnings' => $project->warnings,
            ];
        }

        return [
            'people' => $people,
            'members' => array_map(fn (array $m): array => ['sub' => $m['sub'], 'name' => $m['name'], 'role' => $m['role']], array_values(array_filter($members, fn (array $m): bool => $m['role'] !== 'guest'))),
            'files' => $files,
            'mapping' => json_decode((string) ($run->mapping ?? 'null'), true),
            'options' => json_decode((string) ($run->options ?? 'null'), true),
        ];
    }
}
