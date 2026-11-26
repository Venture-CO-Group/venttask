<?php

declare(strict_types=1);

namespace App\Modules\Projects\Http\Controllers;

use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Projects\Domain\ProjectTemplates;
use Illuminate\Http\JsonResponse;

/** The project templates (spec 7.1) with their names and sections in the user's language. */
final class TemplateController
{
    public function __invoke(Messages $messages): JsonResponse
    {
        $locale = app()->getLocale();

        return new JsonResponse(['data' => array_map(fn (string $key): array => [
            'key' => $key,
            'name' => $messages->text($locale, "templates.name.{$key}"),
            'sections' => array_map(fn (array $s): string => $messages->text($locale, $s['name']), ProjectTemplates::sections($key)),
        ], ProjectTemplates::keys())]);
    }
}
