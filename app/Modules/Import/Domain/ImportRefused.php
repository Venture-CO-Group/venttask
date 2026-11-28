<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A source that cannot be imported as it is; the code says why, in words the wizard can show. */
final class ImportRefused extends HttpException implements HasErrorCode
{
    private function __construct(int $status, private readonly string $failure, string $message)
    {
        parent::__construct($status, $message);
    }

    public function errorCode(): string
    {
        return $this->failure;
    }

    public static function unreadable(): self
    {
        return new self(422, 'import_unreadable', 'This file is neither an Asana export nor a CSV we can read.');
    }

    public static function empty(): self
    {
        return new self(422, 'import_empty', 'This file has no tasks in it.');
    }

    public static function tooLarge(): self
    {
        return new self(413, 'import_too_large', 'This file is larger than an import can take.');
    }

    public static function tooManyFiles(): self
    {
        return new self(422, 'import_too_many_files', 'One import takes at most 50 files.');
    }

    public static function noTitleColumn(): self
    {
        return new self(422, 'import_no_title', 'Choose the column that holds the task names.');
    }
}
