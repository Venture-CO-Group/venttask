<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A source that cannot be imported as it is; the code says why, in words the wizard can show. */
final class ImportRefused extends HttpException implements HasErrorCode
{
    /** @param  array<string, string>  $headers */
    private function __construct(int $status, private readonly string $failure, string $message, array $headers = [])
    {
        parent::__construct($status, $message, null, $headers);
    }

    public function errorCode(): string
    {
        return $this->failure;
    }

    public static function unreadable(): self
    {
        return new self(422, 'import_unreadable', 'This file is not an Asana export, a monday.com Excel export or a CSV we can read.');
    }

    public static function empty(): self
    {
        return new self(422, 'import_empty', 'This file has no tasks in it.');
    }

    public static function tooLarge(): self
    {
        return new self(413, 'import_too_large', 'This file is larger than an import can take.');
    }

    public static function sheetTooLarge(): self
    {
        return new self(413, 'import_sheet_too_large', 'This Excel file is larger than an import can take: at most 10 MB and 50,000 rows.');
    }

    public static function tooManyFiles(): self
    {
        return new self(422, 'import_too_many_files', 'One import takes at most 50 files.');
    }

    public static function apiUnavailable(): self
    {
        return new self(503, 'import_api_unavailable', 'The token import is not available yet; use export files.');
    }

    public static function tokenRejected(): self
    {
        return new self(422, 'import_token_rejected', 'Asana did not accept this token.');
    }

    public static function asanaUnreachable(): self
    {
        return new self(502, 'import_asana_unreachable', 'Asana could not be reached. Try again in a moment.');
    }

    public static function mondayTokenRejected(): self
    {
        return new self(422, 'import_monday_token_rejected', 'monday.com did not accept this token.');
    }

    public static function mondayUnreachable(): self
    {
        return new self(502, 'import_monday_unreachable', 'monday.com could not be reached. Try again in a moment.');
    }

    public static function mondayDailyLimit(): self
    {
        return new self(503, 'import_monday_daily_limit', 'The monday.com account has used up its API calls of today.');
    }

    public static function mondayTooComplex(): self
    {
        return new self(422, 'import_monday_too_complex', 'This board is too large for the monday.com API; use its Excel export.');
    }

    public static function serviceBusy(int $seconds): self
    {
        return new self(429, 'import_service_busy', 'The service asks for a pause. Try again in a moment.', ['Retry-After' => (string) $seconds]);
    }

    /** Forgotten after a day, replaced by the other service's, or another admin's: it has to be given again. */
    public static function tokenGone(): self
    {
        return new self(422, 'import_token_gone', 'The token is no longer here. Connect again.');
    }

    public static function oneService(): self
    {
        return new self(422, 'import_one_service', 'One import reads from one service: start another import for the other one.');
    }

    public static function noTitleColumn(): self
    {
        return new self(422, 'import_no_title', 'Choose the column that holds the task names.');
    }
}
