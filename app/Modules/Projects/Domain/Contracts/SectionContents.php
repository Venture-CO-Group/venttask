<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Contracts;

/** Whether a section still holds tasks (the Tasks module owns project_tasks). */
interface SectionContents
{
    public function hasTasks(string $sectionId): bool;
}
