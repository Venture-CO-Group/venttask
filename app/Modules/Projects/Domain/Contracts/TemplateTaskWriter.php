<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/** Writes a template's sample tasks (the Tasks module implements it; Projects owns no tasks). */
interface TemplateTaskWriter
{
    /** @param  array<string, list<string>>  $titlesBySection  section id → task titles, in order */
    public function write(WorkspaceContext $context, string $projectId, array $titlesBySection): void;
}
