<?php

declare(strict_types=1);

namespace App\Modules\Localization\Application\Queries;

use App\Modules\Localization\Domain\QuickAddParser;
use App\Modules\Localization\Domain\QuickAddResult;
use DateTimeImmutable;

/** Quick add for other modules (spec 6): the parser behind a query, so callers do not reach into Domain. */
final class ParseQuickAdd
{
    public function __construct(private readonly QuickAddParser $parser) {}

    /**
     * @param  array<string, string>  $projects
     * @param  array<string, string>  $people
     * @param  list<string>  $literal
     */
    public function handle(string $text, string $locale, DateTimeImmutable $today, int $weekStart, array $projects, array $people, array $literal = []): QuickAddResult
    {
        return $this->parser->parse($text, $locale, $today, $weekStart, $projects, $people, $literal);
    }
}
