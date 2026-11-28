<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Model;

/**
 * One task as the source gave it, before any mapping: ids are the source's own (Asana gid or a
 * row reference), people are keys into ImportedProject::$people, field values are raw strings or
 * lists keyed by ImportedField::$key. Dates are `Y-m-d`; `dueAt` / instants are ISO-8601 in UTC.
 */
final readonly class ImportedTask
{
    /**
     * @param  list<string>  $followerKeys
     * @param  list<string>  $tags
     * @param  array<string, string|list<string>>  $fields
     * @param  list<string>  $blockedBy  external ids of the tasks this one waits on
     * @param  list<string>  $otherProjects  names of further projects the task also lives in
     * @param  list<ImportedComment>  $comments
     * @param  list<ImportedAttachment>  $attachments
     */
    public function __construct(
        public string $externalId,
        public string $title,
        public string $notes = '',
        public ?string $section = null,
        public ?string $parentExternalId = null,
        public ?string $assigneeKey = null,
        public array $followerKeys = [],
        public ?string $startOn = null,
        public ?string $dueOn = null,
        public ?string $dueAt = null,
        public ?string $completedAt = null,
        public ?string $createdAt = null,
        public array $tags = [],
        public array $fields = [],
        public array $blockedBy = [],
        public array $otherProjects = [],
        public bool $milestone = false,
        public array $comments = [],
        public array $attachments = [],
    ) {}

    public function completed(): bool
    {
        return $this->completedAt !== null;
    }
}
