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
     * @param  list<ImportedTimeEntry>  $timeEntries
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
        /** M6.2: an Asana approval, with its status (pending | approved | changes_requested | rejected). */
        public bool $approval = false,
        public ?string $approvalStatus = null,
        /** M6.4 T5: Asana's "Estimated time" (a duration field, minutes) and its time tracking entries. */
        public ?int $estimateMinutes = null,
        public array $timeEntries = [],
        /**
         * M6.13 (H55 (5)): the Asana CSV's "Actual time" total in minutes — no author, no entries, only the
         * sum — and the day it is dated at (the completion day, else the creation day; Y-m-d).
         */
        public ?int $actualMinutes = null,
        public ?string $actualOn = null,
    ) {}

    /** What the task becomes here (spec 23.2): a milestone only when the run keeps milestones. */
    public function type(bool $keepMilestones): string
    {
        return $this->approval ? 'approval' : ($this->milestone && $keepMilestones ? 'milestone' : 'task');
    }

    public function completed(): bool
    {
        return $this->completedAt !== null;
    }
}
