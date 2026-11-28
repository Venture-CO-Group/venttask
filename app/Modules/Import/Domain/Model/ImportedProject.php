<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/** What one source file holds, normalised: the same shape for every importer (ADR-0009). */
final readonly class ImportedProject
{
    /**
     * @param  list<string>  $sections  in source order
     * @param  list<ImportedField>  $fields
     * @param  array<string, ImportedPerson>  $people  by key
     * @param  list<ImportedTask>  $tasks  parents before their subtasks
     * @param  list<string>  $warnings  translation keys of what could not be read as given
     */
    public function __construct(
        public string $name,
        public ?string $externalId,
        public array $sections,
        public array $fields,
        public array $people,
        public array $tasks,
        public array $warnings = [],
    ) {}

    /** @return array{tasks: int, subtasks: int, sections: int, people: int, fields: int, completed: int, tags: int} */
    public function counts(): array
    {
        $subtasks = count(array_filter($this->tasks, fn (ImportedTask $t): bool => $t->parentExternalId !== null));
        $tags = [];
        foreach ($this->tasks as $task) {
            foreach ($task->tags as $tag) {
                $tags[mb_strtolower($tag)] = true;
            }
        }

        return [
            'tasks' => count($this->tasks) - $subtasks,
            'subtasks' => $subtasks,
            'sections' => count($this->sections),
            'people' => count($this->people),
            'fields' => count($this->fields),
            'completed' => count(array_filter($this->tasks, fn (ImportedTask $t): bool => $t->completed())),
            'tags' => count($tags),
        ];
    }
}
