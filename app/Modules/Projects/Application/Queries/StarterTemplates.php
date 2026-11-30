<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Projects\Domain\ProjectTemplates;
use App\Modules\Projects\Domain\TemplatePayload;

/**
 * The "Venture starters" (spec 7.1; Figma 143:22798): the built-in templates as template payloads,
 * written in one language — the same shape a saved template has, so a starter, a saved template
 * and the onboarding's first project all go through the same writer (M6.5 T6).
 */
final class StarterTemplates
{
    public function __construct(private readonly Messages $messages) {}

    /**
     * @param  bool  $tutorial  spec 12 step 3: three tasks that teach — tick, drag, quick add — at the top of the first column
     * @return array<string, mixed> a normalized project payload
     */
    public function payload(string $key, string $locale, bool $tutorial = false): array
    {
        $node = fn (string $messageKey): array => ['title' => $this->messages->text($locale, $messageKey)];
        $sections = array_map(fn (array $s): array => [
            'name' => $this->messages->text($locale, $s['name']),
            'done' => $s['done'],
            'tasks' => array_map($node, $s['tasks']),
        ], ProjectTemplates::sections($key));
        $loose = [];
        if ($tutorial) {
            $teach = array_map(fn (string $k): array => $node("templates.tutorial.{$k}"), ['tick', 'drag', 'add']);
            if ($sections === []) {
                $loose = $teach;
            } else {
                $sections[0]['tasks'] = [...$teach, ...$sections[0]['tasks']];
            }
        }

        return TemplatePayload::normalize('project', ['sections' => $sections, 'loose' => $loose], null);
    }

    /**
     * The starters for the gallery: key, name, counts and preview, in one language.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $locale): array
    {
        $out = [];
        foreach (ProjectTemplates::keys() as $key) {
            if ($key === 'blank') {
                continue; // "Blank project" is its own entry in the dialog
            }
            $summary = TemplatePayload::summary('project', $this->payload($key, $locale));
            $out[] = [
                'id' => "starter:{$key}",
                'kind' => 'project',
                'scope' => 'starter',
                'name' => $this->messages->text($locale, "templates.name.{$key}"),
                'description' => $this->messages->text($locale, "templates.description.{$key}"),
                'color' => null,
                'sections' => $summary['sections'],
                'tasks' => $summary['tasks'],
                'subtasks' => $summary['subtasks'],
                'preview' => $summary['preview'],
                'mine' => false,
                'can_manage' => false,
            ];
        }

        return $out;
    }
}
