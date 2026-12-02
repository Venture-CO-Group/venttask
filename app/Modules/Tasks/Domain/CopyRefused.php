<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** M7.13 (ADR-0026): why a copy into another workspace was refused — a stable code for the dialog. */
final class CopyRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, string $message, private readonly string $errorCode)
    {
        parent::__construct($status, $message);
    }

    /** The same workspace: that is Duplicate. */
    public static function sameWorkspace(): self
    {
        return new self(422, 'Pick another workspace; to copy within this one, duplicate the task.', 'copy_same_workspace');
    }

    /** The target project is visible but the person may not add tasks to it (the dialog's inline error). */
    public static function projectReadOnly(): self
    {
        return new self(403, 'You cannot add tasks to this project.', 'copy_project_read_only');
    }

    /** A workspace guest does not take a task out of the workspace. */
    public static function guest(): self
    {
        return new self(403, 'Guests cannot copy tasks to another workspace.', 'copy_guest');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
