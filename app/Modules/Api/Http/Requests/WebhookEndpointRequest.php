<?php

declare(strict_types=1);

namespace App\Modules\Api\Http\Requests;

use App\Modules\Api\Application\Actions\ManageWebhookEndpoints;
use App\Modules\Api\Domain\EgressPolicy;
use App\Modules\Api\Domain\WebhookEvents;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST: url and events required) or change (PATCH: any of them) a webhook endpoint. The shape
 * only — the egress rule, the project's visibility and "at least one event" are the Action's.
 */
final class WebhookEndpointRequest extends FormRequest
{
    public function authorize(): bool
    {
        // ManageWebhookEndpoints decides; checked here too so a member's invalid body is a 404, not a 422.
        $context = app()->bound(WorkspaceContext::class) ? app(WorkspaceContext::class) : null;
        if (! $context instanceof WorkspaceContext || ! ManageWebhookEndpoints::canManage($context)) {
            throw new ResourceNotFound;
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'url' => [$required, 'string', 'max:'.EgressPolicy::MAX_URL],
            'events' => [$required, 'array', 'min:1', 'max:'.count(WebhookEvents::TYPES)],
            'events.*' => ['string', 'distinct', Rule::in(WebhookEvents::TYPES)],
            'project_id' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'events.required' => 'webhooks.errors.events_required',
            'events.min' => 'webhooks.errors.events_required',
            'url.required' => 'webhooks.errors.url_invalid',
            'url.max' => 'webhooks.errors.url_invalid',
        ];
    }

    /** @return array{url?: string, events?: list<string>, project_id?: string|null} */
    public function changes(): array
    {
        /** @var array{url?: string, events?: list<string>, project_id?: string|null} $valid */
        $valid = $this->safe()->only(['url', 'events', 'project_id']);

        return $valid;
    }
}
