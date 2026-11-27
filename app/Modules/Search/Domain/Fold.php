<?php

declare(strict_types=1);

namespace App\Modules\Search\Domain;

use Normalizer;

/**
 * Text without case and accents (ő→o, ß→ss, ё→е, ł→l): the engine folds most of it itself; what it
 * does not (ß, ł, ø, đ) is indexed folded too, and people are matched the same way.
 */
final class Fold
{
    public static function text(string $text): string
    {
        $decomposed = Normalizer::normalize(mb_strtolower($text), Normalizer::FORM_D);
        $plain = preg_replace('/\p{Mn}+/u', '', is_string($decomposed) ? $decomposed : mb_strtolower($text));

        return strtr((string) $plain, ['ß' => 'ss', 'ł' => 'l', 'ø' => 'o', 'đ' => 'd', 'æ' => 'ae', 'œ' => 'oe']);
    }
}
