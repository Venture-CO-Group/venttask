<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain\Contracts;

use App\Modules\Import\Domain\Model\Detection;
use App\Modules\Import\Domain\Model\ImportedProject;
use App\Modules\Import\Domain\Model\Source;

/**
 * One source format (ADR-0009). An importer only reads: it turns a source into the normalised
 * ImportedProject. Mapping, the run, its report and its undo are the same for every format and
 * live in the Application layer (M4.2). monday.com came in as one in M8.1 (ADR-0028).
 */
interface Importer
{
    /** asana_csv | asana_json | monday_xlsx | generic_csv */
    public function format(): string;

    /** Whether this source is in this importer's format (cheap: looks at the head of the file). */
    public function accepts(Source $source): bool;

    public function detect(Source $source): Detection;

    /** @return array{columns: list<string>, rows: list<array<string, string>>} the first rows as they are */
    public function preview(Source $source, int $limit = 20): array;

    /**
     * @param  array<string, string>|null  $columns  null: nothing was chosen; for a generic CSV: role → column name (title, notes,
     *                                               section, assignee, assignee_email, start_on, due_on, completed_at, tags, parent)
     */
    public function read(Source $source, ?array $columns = null): ImportedProject;
}
