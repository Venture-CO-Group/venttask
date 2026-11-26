<?php

declare(strict_types=1);

namespace App\Modules\Localization\Domain;

/** The parsed title and its tokens (character offsets into the typed text, for the chips). */
final readonly class QuickAddResult
{
    /** @param  list<array{type: string, start: int, end: int, text: string, value: string}>  $tokens */
    public function __construct(public string $title, public array $tokens) {}

    public function value(string $type): ?string
    {
        foreach ($this->tokens as $token) {
            if ($token['type'] === $type) {
                return $token['value'];
            }
        }

        return null;
    }
}
