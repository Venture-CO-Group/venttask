<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Requests;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\TimeRules;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

/** M6.4 T5: a manual time entry (POST) or a change of one's own (PATCH): a duration or from–to, a day, a note. */
final class TimeEntryRequest extends FormRequest
{
    private const INSTANT = 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.v\Z';

    /** Visibility before validation: a task one cannot see answers 404, never 422 (rules 1, 2). */
    public function authorize(): bool
    {
        if (app(TaskAccess::class)->roleForId(app(WorkspaceContext::class), (string) $this->route('task')) === null) {
            throw new ResourceNotFound;
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');

        return [
            'minutes' => [$create ? 'required_without:started_at' : 'sometimes', 'nullable', 'integer', 'min:1', 'max:'.TimeRules::MAX_MANUAL_MINUTES, 'prohibits:started_at,ended_at'],
            'started_at' => ['sometimes', 'nullable', 'required_with:ended_at', self::INSTANT],
            'ended_at' => ['sometimes', 'nullable', 'required_with:started_at', self::INSTANT],
            'spent_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            // M6.10 (dev note 3 of 155:26242): a finished Pomodoro round; anything else is manual.
            'source' => $create ? ['sometimes', 'string', 'in:manual,pomodoro'] : ['prohibited'],
        ];
    }

    /** @return array{minutes?: int|null, spent_on?: string|null, started_at?: \DateTimeInterface|null, ended_at?: \DateTimeInterface|null, note?: string|null, source?: string} */
    public function entry(): array
    {
        $data = $this->validated();
        foreach (['started_at', 'ended_at'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = Carbon::parse((string) $data[$key])->utc();
            }
        }
        if (isset($data['minutes'])) {
            $data['minutes'] = (int) $data['minutes'];
        }

        /** @var array{minutes?: int|null, spent_on?: string|null, started_at?: \DateTimeInterface|null, ended_at?: \DateTimeInterface|null, note?: string|null, source?: string} */
        return array_filter($data, fn ($v, $k) => $v !== null || $k === 'note', ARRAY_FILTER_USE_BOTH);
    }
}
