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
            // M6.10 (Figma 160:26564): 30-minute steps — any H:i is still taken (/v1) and stored floored to its half hour (closing review I3).
            'digest.time' => ['sometimes', 'date_format:H:i'],
            'digest.weekday' => ['sometimes', 'nullable', 'integer', Rule::in([1, 2, 3, 4, 5, 6, 7])],
            'digest.days' => ['sometimes', 'array', 'max:7'],
            'digest.days.*' => ['integer', Rule::in([1, 2, 3, 4, 5, 6, 7])],
            'digest.frequency' => ['sometimes', Rule::in(NotificationSettings::FREQUENCIES)],
            'workdays' => ['sometimes', 'array', 'min:1', 'max:7'],
            'workdays.*' => ['integer', Rule::in([1, 2, 3, 4, 5, 6, 7])],
            'quiet.enabled' => ['sometimes', 'boolean'],
            'quiet.from' => $time,
            'quiet.to' => $time,
            'reminders.day_before' => ['sometimes', 'boolean'],
            'reminders.on_due' => ['sometimes', 'boolean'],
            // M6.10 extra 6 (Figma 160:26609).
            'more.follow_own_projects' => ['sometimes', 'boolean'],
            'more.own_actions' => ['sometimes', 'boolean'],
        ];
        foreach (NotificationSettings::GROUPS as $group) {
            foreach (['app', 'email', 'digest', 'push'] as $channel) {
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
            foreach (['app', 'email', 'digest', 'push'] as $channel) {
                if (isset($valid['events'][$group][$channel])) {
                    $events[$group][$channel] = (bool) $valid['events'][$group][$channel];
                }
            }
        }

        $digest = array_intersect_key($valid['digest'] ?? [], array_flip(['enabled', 'time', 'days', 'frequency', 'weekday']));
        if (isset($digest['time'])) {
            $digest['time'] = NotificationSettings::halfHour((string) $digest['time']);
        }

        return array_filter([
            'events' => $events,
            'digest' => $digest,
            'quiet' => array_intersect_key($valid['quiet'] ?? [], array_flip(['enabled', 'from', 'to'])),
            'workdays' => isset($valid['workdays']) ? self::days($valid['workdays']) : null,
            'reminders' => array_map('boolval', array_intersect_key($valid['reminders'] ?? [], array_flip(['day_before', 'on_due']))),
            'more' => array_map('boolval', array_intersect_key($valid['more'] ?? [], array_flip(['follow_own_projects', 'own_actions']))),
        ]);
    }

    /**
     * @param  array<mixed>  $days
     * @return list<int> ISO days, once each, Monday first
     */
    private static function days(array $days): array
    {
        $days = array_values(array_unique(array_map('intval', $days)));
        sort($days);

        return $days;
    }
}
