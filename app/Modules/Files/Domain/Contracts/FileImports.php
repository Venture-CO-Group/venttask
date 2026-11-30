<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * An attachment brought in by an import (spec 11.3): stored like an upload and scanned before
 * anyone can preview it (rule 9). Blocked types and an exhausted quota are refused (null).
 */
interface FileImports
{
    /** @param  string|null  $origin  'email' (M6.8 I2): an outsider's file — it opens only once the scan says clean */
    public function store(WorkspaceContext $context, string $taskId, string $name, string $bytes, ?string $origin = null): ?string;

    /**
     * Undo of a run: its files are removed like a removal in the UI (the bytes go with the 30-day purge).
     *
     * @param  list<string>  $fileIds
     */
    public function remove(WorkspaceContext $context, array $fileIds): void;
}
