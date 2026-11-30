<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use App\Modules\Platform\Domain\Contracts\HasErrorContext;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 422 — ventSSO cannot write this field yet (HUMAN-QUEUE H42): it is changed in ventSSO itself. */
final class ProfileFieldReadOnly extends HttpException implements HasErrorCode, HasErrorContext
{
    /** @param  list<string>  $fields */
    public function __construct(private readonly array $fields)
    {
        parent::__construct(422, 'These fields are changed in your Venture account (ventSSO).');
    }

    public function errorCode(): string
    {
        return 'profile_field_read_only';
    }

    public function errorContext(): array
    {
        return ['fields' => $this->fields];
    }
}
