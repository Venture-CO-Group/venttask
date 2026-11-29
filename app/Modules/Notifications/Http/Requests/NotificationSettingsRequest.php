<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Requests;

use App\Modules\Notifications\Application\Queries\NotificationSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class NotificationSettingsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $time = ['sometimes', 'date_format:H:i'];
        $rules = [
            'events' => ['sometimes', 'array'],
            'digest.enabled' => ['sometimes', 'boolean'],
            'digest.time' => $time,
            'digest.days' => ['sometimes', 'array', 'max:7'],
            'digest.days.*' => ['integer', Rule::in([1, 2, 3, 4, 5, 6, 7])],
            'quiet.enabled' => ['sometimes', 'boolean'],
            'quiet.from' => $time,
            'quiet.to' => $time,
            'reminders.day_before' => ['sometimes', 'boolean'],
            'reminders.on_due' => ['sometimes', 'boolean'],
        ];
        foreach (NotificationSettings::GROUPS as $group) {
            foreach (['app', 'email', 'digest'] as $channel) {
                $rules["events.{$group}.{$channel}"] = ['sometimes', 'boolean'];
            }
        }

        return $rules;
    }

    /** @return array<string, mixed> only the known keys, typed */
    public function settings(): array
    {
        $valid = $this->validated();
        $events = [];
        foreach (NotificationSettings::GROUPS as $group) {
            foreach (['app', 'email', 'digest'] as $channel) {
                if (isset($valid['events'][$group][$channel])) {
                    $events[$group][$channel] = (bool) $valid['events'][$group][$channel];
                }
            }
        }

        return array_filter([
            'events' => $events,
            'digest' => array_intersect_key($valid['digest'] ?? [], array_flip(['enabled', 'time', 'days'])),
            'quiet' => array_intersect_key($valid['quiet'] ?? [], array_flip(['enabled', 'from', 'to'])),
            'reminders' => array_map('boolval', array_intersect_key($valid['reminders'] ?? [], array_flip(['day_before', 'on_due']))),
        ]);
    }
}
