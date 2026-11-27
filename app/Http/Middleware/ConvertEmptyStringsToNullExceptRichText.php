<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Support\Str;

/**
 * Empty strings become null — except inside rich text (Tiptap JSON: comment bodies, descriptions),
 * whose text nodes are content as typed; touching them breaks the document.
 */
final class ConvertEmptyStringsToNullExceptRichText extends ConvertEmptyStringsToNull
{
    /** The request keys that carry rich text (TrimStrings skips the same ones). */
    public const RICH_TEXT = ['body.*', 'description.*'];

    protected function transform($key, $value)
    {
        return Str::is(self::RICH_TEXT, $key) ? $value : parent::transform($key, $value);
    }
}
