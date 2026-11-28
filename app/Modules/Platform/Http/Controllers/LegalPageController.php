<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use App\Modules\Localization\Domain\SupportedLocale;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * /legal/{doc}/{locale} — the terms, the privacy notice and the DPA (resources/legal, written in
 * Hungarian and English; the other languages read the English one). Markdown from this repository,
 * rendered without raw HTML. The drafts say so themselves until the lawyer's review (H8).
 */
final class LegalPageController
{
    private const DOCS = ['terms' => 'aszf', 'privacy' => 'adatkezeles', 'dpa' => 'dpa'];

    public function __invoke(string $doc, string $locale): Response
    {
        $language = SupportedLocale::from($locale);
        $source = $language === SupportedLocale::Hungarian ? 'hu' : 'en';
        $file = resource_path('legal/'.self::DOCS[$doc].".{$source}.md");
        abort_unless(is_file($file), 404);
        $markdown = (string) file_get_contents($file);
        $title = preg_match('/^#\s+(.+)$/m', $markdown, $m) === 1 ? trim($m[1]) : 'ventTask';

        return response()->view('legal', [
            'locale' => $source,
            'title' => $title,
            'body' => Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]),
        ]);
    }
}
