<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\DocTemplatePayload;
use App\Modules\Projects\Domain\DocTemplates;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.2 (b), Figma 167:26654 dev note 1: the doc templates a page can start from in one project —
 * the built-in ones (in the reader's language), the workspace's and this project's own — and one
 * template's title and body. A template of another project, a deleted one or one the person does
 * not see is 404 (rule 2); a template never carries a file (images and attachments are left out).
 */
final class DocTemplateContent
{
    private const STARTER = 'starter:';

    public function __construct(
        private readonly Messages $messages,
        private readonly Templates $templates,
    ) {}

    /**
     * The built-in ones with their body, in one language.
     *
     * @return list<array<string, mixed>>
     */
    public function starters(string $locale): array
    {
        $out = [];
        foreach (DocTemplates::keys() as $key) {
            $name = $this->messages->text($locale, "msgdocs.doctemplates.name.{$key}");
            $out[] = [
                'id' => self::STARTER.$key, 'kind' => 'doc', 'scope' => 'starter', 'name' => $name, 'title' => $name,
                'body' => $this->starterBody($key, $locale), 'mine' => false, 'can_manage' => false,
            ];
        }

        return $out;
    }

    /**
     * What a new page of $projectId starts with: "starter:<key>" or a saved template's id.
     *
     * @return array{title: string, body: array<string, mixed>}
     */
    public function for(WorkspaceContext $context, string $projectId, string $ref, string $locale): array
    {
        if (str_starts_with($ref, self::STARTER)) {
            $key = substr($ref, strlen(self::STARTER));
            if (! DocTemplates::exists($key)) {
                throw new ResourceNotFound;
            }

            return ['title' => $this->messages->text($locale, "msgdocs.doctemplates.name.{$key}"), 'body' => $this->starterBody($key, $locale)];
        }
        $template = $this->templates->find($context, $ref, 'doc');
        if ($template->scope === 'project' && $template->project_id !== $projectId) {
            throw new ResourceNotFound; // another project's template is not offered here
        }

        return DocTemplatePayload::content((array) $template->payload, $context->workspaceId);
    }

    /** @return array<string, mixed> */
    private function starterBody(string $key, string $locale): array
    {
        return DocTemplates::body($key, fn (string $k): string => $this->messages->text($locale, $k));
    }
}
