<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Queries;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Out of office (M6.1, Figma 135:16380): one row per account, the same in every workspace. "Away"
 * means today — in the person's own time zone — falls between the first and the last day; it ends
 * by itself. Other modules read it here: the pickers' warning, the Inbox-only routing, the digest.
 */
final class OutOfOffice
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProfileNames $names,
    ) {}

    /**
     * The account's own setting (active or planned), for the settings tab.
     *
     * @return array{starts_on: string, ends_on: string, message: string|null, delegate: array{sub: string, name: string}|null, pause_digest: bool, inbox_only: bool, active: bool}|null
     */
    public function mine(string $sub, ?DateTimeImmutable $now = null): ?array
    {
        $row = $this->db->table('user_out_of_office as o')->leftJoin('user_profiles as p', 'p.sub', '=', 'o.sub')
            ->where('o.sub', $sub)->first(['o.*', 'p.timezone']);
        if ($row === null) {
            return null;
        }
        $delegate = is_string($row->delegate_sub) ? $row->delegate_sub : null;

        return [
            'starts_on' => (string) $row->starts_on,
            'ends_on' => (string) $row->ends_on,
            'message' => is_string($row->message) ? $row->message : null,
            'delegate' => $delegate === null ? null : ['sub' => $delegate, 'name' => $this->names->of([$delegate])[$delegate] ?? ''],
            'pause_digest' => (bool) $row->pause_digest,
            'inbox_only' => (bool) $row->inbox_only,
            'active' => self::covers($row, $now ?? now()->toDateTimeImmutable()),
        ];
    }

    /**
     * Who of these people is away today, with the last day and who covers (pickers, mentions).
     *
     * @param  list<string>  $subs
     * @return array<string, array{until: string, message: string|null, delegate: array{sub: string, name: string}|null}>
     */
    public function activeFor(array $subs, ?DateTimeImmutable $now = null): array
    {
        if ($subs === []) {
            return [];
        }
        $now ??= now()->toDateTimeImmutable();
        // A day either side of UTC's today: the person's own today is decided below, per time zone.
        $rows = $this->db->table('user_out_of_office as o')->leftJoin('user_profiles as p', 'p.sub', '=', 'o.sub')
            ->whereIn('o.sub', array_values(array_unique($subs)))
            ->where('o.starts_on', '<=', $now->modify('+1 day')->format('Y-m-d'))
            ->where('o.ends_on', '>=', $now->modify('-1 day')->format('Y-m-d'))
            ->get(['o.sub', 'o.ends_on', 'o.starts_on', 'o.message', 'o.delegate_sub', 'p.timezone'])
            ->filter(fn (object $r): bool => self::covers($r, $now));
        $names = $this->names->of($rows->pluck('delegate_sub')->filter(fn ($s): bool => is_string($s))->map(fn ($s): string => (string) $s)->values()->all());

        return $rows->mapWithKeys(fn (object $r): array => [(string) $r->sub => [
            'until' => (string) $r->ends_on,
            'message' => is_string($r->message) ? $r->message : null,
            'delegate' => is_string($r->delegate_sub) ? ['sub' => $r->delegate_sub, 'name' => $names[$r->delegate_sub] ?? ''] : null,
        ]])->all();
    }

    /**
     * M6.3 N8: who of these people is away on some day between $from and $to (Y-m-d, inclusive) —
     * the Workload subtracts those days from their capacity. Dates only, no message or delegate.
     *
     * @param  list<string>  $subs
     * @return array<string, array{starts_on: string, ends_on: string}>
     */
    public function rangesFor(array $subs, string $from, string $to): array
    {
        if ($subs === []) {
            return [];
        }

        return $this->db->table('user_out_of_office')->whereIn('sub', array_values(array_unique($subs)))
            ->where('starts_on', '<=', $to)->where('ends_on', '>=', $from)
            ->get(['sub', 'starts_on', 'ends_on'])
            ->mapWithKeys(fn (object $r): array => [(string) $r->sub => ['starts_on' => substr((string) $r->starts_on, 0, 10), 'ends_on' => substr((string) $r->ends_on, 0, 10)]])
            ->all();
    }

    /**
     * How the person's notifications behave right now: null when not away.
     *
     * @return array{pause_digest: bool, inbox_only: bool}|null
     */
    public function routing(string $sub, ?DateTimeImmutable $now = null): ?array
    {
        $row = $this->db->table('user_out_of_office as o')->leftJoin('user_profiles as p', 'p.sub', '=', 'o.sub')
            ->where('o.sub', $sub)->first(['o.starts_on', 'o.ends_on', 'o.pause_digest', 'o.inbox_only', 'p.timezone']);

        return $row !== null && self::covers($row, $now ?? now()->toDateTimeImmutable())
            ? ['pause_digest' => (bool) $row->pause_digest, 'inbox_only' => (bool) $row->inbox_only]
            : null;
    }

    private static function covers(object $row, DateTimeImmutable $now): bool
    {
        try {
            $zone = new DateTimeZone(is_string($row->timezone ?? null) ? $row->timezone : 'UTC');
        } catch (Throwable) {
            $zone = new DateTimeZone('UTC');
        }
        $today = $now->setTimezone($zone)->format('Y-m-d');

        return (string) $row->starts_on <= $today && $today <= (string) $row->ends_on;
    }
}
