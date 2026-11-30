<?php

declare(strict_types=1);

namespace App\Modules\Localization\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Quick add (spec 6, UI/UX 5.2): finds a due date, #project, @person and ! priority in a typed
 * title — deterministic, no AI. The words come from data tables (Data/quickadd/{locale}.json);
 * the user's language first, English always accepted. Two dates in one title are ambiguous: then
 * no date is taken. Text the user turned back into plain text (Backspace on a chip) is passed in
 * $literal and left alone.
 */
final class QuickAddParser
{
    /** @var array<string, array<string, mixed>> */
    private static array $tables = [];

    /**
     * @param  array<string, string>  $projects  id → name (the candidates for #)
     * @param  array<string, string>  $people  sub → name (the candidates for @)
     * @param  list<string>  $literal  substrings to keep as text
     */
    public function parse(string $text, string $locale, DateTimeImmutable $today, int $weekStart = 1, array $projects = [], array $people = [], array $literal = []): QuickAddResult
    {
        $vocabulary = $this->vocabulary($locale);
        $tokens = [];
        $taken = [];
        foreach ($literal as $keep) {
            $at = $keep === '' ? false : mb_stripos($text, $keep);
            if ($at !== false) {
                $taken[] = [$at, $at + mb_strlen($keep)];
            }
        }

        // ---- dates: collect every candidate; exactly one is taken -------------------------------
        $dates = [];
        foreach ($this->dateCandidates($text, $vocabulary, $today, $weekStart) as $candidate) {
            if (! self::overlaps($candidate['start'], $candidate['end'], $taken)
                && ! self::overlapsAny($candidate, $dates)) {
                $dates[] = $candidate;
            }
        }
        if (count($dates) === 1 && $dates[0]['value'] !== null) {
            $date = $dates[0];
            [$date['start'], $date['text']] = $this->withPrefix($text, $date['start'], $date['text'], $vocabulary['prefixes']);
            $tokens[] = ['type' => 'due', 'start' => $date['start'], 'end' => $date['end'], 'text' => $date['text'], 'value' => $date['value'], ...(isset($date['from']) ? ['range_start' => $date['from']] : [])];
            $taken[] = [$date['start'], $date['end']];
        }

        // ---- #project, @person, ! priority ------------------------------------------------------
        foreach ($this->matches('/(?<![\p{L}\p{N}#])#([\p{L}\p{N}_-]+)/u', $text) as [$start, $end, $whole, $word]) {
            $id = self::unique($word, $projects);
            if ($id !== null && ! self::overlaps($start, $end, $taken) && ! self::hasType($tokens, 'project')) {
                $tokens[] = ['type' => 'project', 'start' => $start, 'end' => $end, 'text' => $whole, 'value' => $id];
                $taken[] = [$start, $end];
            }
        }
        foreach ($this->matches('/(?<![\p{L}\p{N}@.])@([\p{L}\p{N}_.-]+)/u', $text) as [$start, $end, $whole, $word]) {
            $sub = self::unique($word, $people);
            if ($sub !== null && ! self::overlaps($start, $end, $taken) && ! self::hasType($tokens, 'assignee')) {
                $tokens[] = ['type' => 'assignee', 'start' => $start, 'end' => $end, 'text' => $whole, 'value' => $sub];
                $taken[] = [$start, $end];
            }
        }
        $bangs = array_values(array_filter($this->matches('/(?<!\S)(!{1,3})(?!\S)/u', $text), fn (array $m): bool => ! self::overlaps($m[0], $m[1], $taken)));
        if (count($bangs) === 1) {
            [$start, $end, $whole] = $bangs[0];
            $tokens[] = ['type' => 'priority', 'start' => $start, 'end' => $end, 'text' => $whole, 'value' => [1 => 'medium', 2 => 'high', 3 => 'urgent'][mb_strlen($whole)]];
        }

        usort($tokens, fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return new QuickAddResult(self::titleWithout($text, $tokens), $tokens);
    }

    /** @return array<string, mixed> the locale's table merged with English (always accepted) */
    private function vocabulary(string $locale): array
    {
        $own = $this->table((SupportedLocale::tryFrom($locale) ?? SupportedLocale::English)->value);
        if ($locale === 'en') {
            return $own;
        }
        $en = $this->table('en');
        $merged = $own;
        foreach (['today', 'tomorrow', 'day_after_tomorrow', 'next_week', 'prefixes', 'connectors', 'day_suffixes'] as $key) {
            $merged[$key] = array_values(array_unique([...($own[$key] ?? []), ...($en[$key] ?? [])]));
        }
        foreach (['weekdays', 'months'] as $key) {
            foreach ($own[$key] as $i => $words) {
                $merged[$key][$i] = array_values(array_unique([...$words, ...$en[$key][$i]]));
            }
        }

        return $merged;
    }

    /** @return array<string, mixed> */
    private function table(string $locale): array
    {
        if (! isset(self::$tables[$locale])) {
            $path = __DIR__.'/../Data/quickadd/'.$locale.'.json';
            $data = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                throw new InvalidArgumentException("Invalid quick add table: {$locale}");
            }
            self::$tables[$locale] = $data;
        }

        return self::$tables[$locale];
    }

    /**
     * @param  array<string, mixed>  $v
     * @return list<array{start: int, end: int, text: string, value: string|null, from?: string}>
     */
    private function dateCandidates(string $text, array $v, DateTimeImmutable $today, int $weekStart): array
    {
        $out = [];
        $phrase = fn (array $words): string => implode('|', array_map(fn (string $w): string => preg_quote($w, '/'), self::longestFirst($words)));
        $word = fn (string $alternatives): string => '/(?<![\p{L}\p{N}])(?:'.$alternatives.')(?![\p{L}\p{N}])/iu';

        $relative = [
            [$v['day_after_tomorrow'] ?? [], 2],
            [$v['tomorrow'], 1],
            [$v['today'], 0],
        ];
        foreach ($relative as [$words, $days]) {
            if ($words === []) {
                continue;
            }
            foreach ($this->matches($word($phrase($words)), $text) as [$start, $end, $whole]) {
                $out[] = ['start' => $start, 'end' => $end, 'text' => $whole, 'value' => $today->modify("+{$days} days")->format('Y-m-d')];
            }
        }
        foreach ($this->matches($word($phrase($v['next_week'])), $text) as [$start, $end, $whole]) {
            $back = ((int) $today->format('w') - $weekStart + 7) % 7;
            $out[] = ['start' => $start, 'end' => $end, 'text' => $whole, 'value' => $today->modify('-'.$back.' days')->modify('+7 days')->format('Y-m-d')];
        }
        foreach ($v['weekdays'] as $index => $words) {
            foreach ($this->matches('/(?<![\p{L}\p{N}])(?:'.$phrase($words).')(?![\p{L}\p{N}])/iu', $text) as [$start, $end, $whole]) {
                $target = $index + 1; // ISO: Monday 1 … Sunday 7
                $ahead = ($target - (int) $today->format('N') + 7) % 7; // the same weekday is today
                $out[] = ['start' => $start, 'end' => $end, 'text' => $whole, 'value' => $today->modify("+{$ahead} days")->format('Y-m-d')];
            }
        }

        // Month dates: "dec 3", "3 dec", "3. Dez.", "3 de diciembre", "december 3." — a month name alone is no date.
        $months = [];
        foreach ($v['months'] as $index => $words) {
            foreach ($words as $w) {
                $months[mb_strtolower($w)] = $index + 1;
            }
        }
        $monthAlt = $phrase(array_keys($months));
        $connector = isset($v['connectors']) && $v['connectors'] !== [] ? '(?:\s+(?:'.$phrase($v['connectors']).'))?' : '';
        // A case ending after the day number belongs to the date ("dec. 3-án", "3-ig").
        $suffix = isset($v['day_suffixes']) && $v['day_suffixes'] !== [] ? '(?:-(?:'.$phrase($v['day_suffixes']).'))?' : '';
        $patterns = [
            'day_month' => '/(?<![\p{L}\p{N}])(\d{1,2})\.?'.$suffix.$connector.'\s*('.$monthAlt.')\.?(?![\p{L}\p{N}])/iu',
            'month_day' => '/(?<![\p{L}\p{N}])('.$monthAlt.')\.?\s*(\d{1,2})\.?'.$suffix.'(?![\p{L}\p{N}])/iu',
        ];
        foreach ($patterns as $order => $pattern) {
            if (preg_match_all($pattern, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($found as $m) {
                $day = (int) ($order === 'day_month' ? $m[1][0] : $m[2][0]);
                $month = $months[mb_strtolower($order === 'day_month' ? $m[2][0] : $m[1][0])] ?? null;
                $start = mb_strlen(substr($text, 0, $m[0][1]));
                $whole = $m[0][0];
                $out[] = ['start' => $start, 'end' => $start + mb_strlen($whole), 'text' => $whole, 'value' => $month === null ? null : self::nextDate($today, $month, $day)];
            }
        }

        // M6.2 T4 ranges inside one month: "Mar 3-7", "márc. 3–7.", "3.–7. März", "3–7 марта", "3-7 de marzo".
        $dash = '\s*[-–—]\s*';
        $ranges = [
            'month_range' => '/(?<![\p{L}\p{N}])('.$monthAlt.')\.?\s*(\d{1,2})\.?'.$dash.'(\d{1,2})\.?'.$suffix.'(?![\p{L}\p{N}])/iu',
            'range_month' => '/(?<![\p{L}\p{N}])(\d{1,2})\.?'.$dash.'(\d{1,2})\.?'.$suffix.$connector.'\s*('.$monthAlt.')\.?(?![\p{L}\p{N}])/iu',
        ];
        foreach ($ranges as $order => $pattern) {
            if (preg_match_all($pattern, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($found as $m) {
                [$monthWord, $from, $to] = $order === 'month_range' ? [$m[1][0], (int) $m[2][0], (int) $m[3][0]] : [$m[3][0], (int) $m[1][0], (int) $m[2][0]];
                $month = $months[mb_strtolower($monthWord)] ?? null;
                $first = $month === null || $from >= $to ? null : self::nextDate($today, $month, $from);
                $year = $first === null ? null : (int) substr($first, 0, 4);
                $last = $year !== null && $month !== null && checkdate($month, $to, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $to) : null;
                $start = mb_strlen(substr($text, 0, $m[0][1]));
                $whole = $m[0][0];
                // An impossible range is still a date-like phrase: it blocks the single dates inside it.
                $out[] = ['start' => $start, 'end' => $start + mb_strlen($whole), 'text' => $whole, 'value' => $last, ...($last !== null ? ['from' => $first] : [])];
            }
        }

        // Longest first, so "day after tomorrow" wins over "tomorrow" and "3 dec" over a stray "dec".
        usort($out, fn (array $a, array $b): int => ($b['end'] - $b['start']) <=> ($a['end'] - $a['start']) ?: $a['start'] <=> $b['start']);

        return $out;
    }

    private static function nextDate(DateTimeImmutable $today, int $month, int $day): ?string
    {
        $year = (int) $today->format('Y');
        // This year or the next — and a leap day waits for the next year that has one.
        foreach ([$year, $year + 1, $year + 2, $year + 3, $year + 4] as $y) {
            if (! checkdate($month, $day, $y)) {
                continue;
            }
            $date = $today->setDate($y, $month, $day);
            if ($date->format('Y-m-d') >= $today->format('Y-m-d')) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    /**
     * A prefix right before the date ("on", "am", "в") goes with it, out of the title.
     *
     * @param  list<string>  $prefixes
     * @return array{0: int, 1: string}
     */
    private function withPrefix(string $text, int $start, string $token, array $prefixes): array
    {
        $before = mb_substr($text, 0, $start);
        foreach (self::longestFirst($prefixes) as $prefix) {
            if (preg_match('/(?<![\p{L}\p{N}])('.preg_quote($prefix, '/').')\s+$/iu', $before, $m, PREG_OFFSET_CAPTURE) === 1) {
                $at = mb_strlen(substr($before, 0, $m[1][1]));

                return [$at, mb_substr($text, $at, $start - $at).$token];
            }
        }

        return [$start, $token];
    }

    /** @return list<array{0: int, 1: int, 2: string, 3?: string}> start, end (characters), whole match, first group */
    private function matches(string $pattern, string $text): array
    {
        if (preg_match_all($pattern, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        return array_map(function (array $m) use ($text): array {
            $start = mb_strlen(substr($text, 0, $m[0][1]));
            $row = [$start, $start + mb_strlen($m[0][0]), $m[0][0]];
            if (isset($m[1])) {
                $row[] = $m[1][0];
            }

            return $row;
        }, $found);
    }

    /** @param  array<string, string>  $candidates  key → name; null unless exactly one matches */
    private static function unique(string $word, array $candidates): ?string
    {
        $needle = self::normalise($word);
        $exact = [];
        $prefix = [];
        foreach ($candidates as $key => $name) {
            $full = self::normalise($name);
            $words = array_map(self::normalise(...), preg_split('/\s+/u', $name) ?: []);
            if ($full === $needle || in_array($needle, $words, true)) {
                $exact[] = (string) $key;
            } elseif ($needle !== '' && str_starts_with($full, $needle)) {
                $prefix[] = (string) $key;
            }
        }
        if (count($exact) === 1) {
            return $exact[0];
        }

        return $exact === [] && count($prefix) === 1 ? $prefix[0] : null;
    }

    /** Lower case, accents off, letters and digits only: "Ügyfél-projekt" → "ugyfelprojekt". */
    public static function normalise(string $text): string
    {
        $text = mb_strtolower($text);
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        $plain = preg_replace('/\p{Mn}/u', '', $decomposed === false ? $text : $decomposed) ?? $text;

        return preg_replace('/[^\p{L}\p{N}]/u', '', $plain) ?? $plain;
    }

    /** @param  list<array{start: int, end: int}>  $tokens */
    private static function titleWithout(string $text, array $tokens): string
    {
        $title = '';
        $at = 0;
        foreach ($tokens as $token) {
            $title .= mb_substr($text, $at, $token['start'] - $at).' ';
            $at = $token['end'];
        }
        $title .= mb_substr($text, $at);

        return trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
    }

    /** @param  list<array{0: int, 1: int}>  $ranges */
    private static function overlaps(int $start, int $end, array $ranges): bool
    {
        foreach ($ranges as [$s, $e]) {
            if ($start < $e && $end > $s) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{start: int, end: int}  $candidate
     * @param  list<array{start: int, end: int}>  $taken
     */
    private static function overlapsAny(array $candidate, array $taken): bool
    {
        return self::overlaps($candidate['start'], $candidate['end'], array_map(fn (array $t): array => [$t['start'], $t['end']], $taken));
    }

    /** @param  list<array{type: string}>  $tokens */
    private static function hasType(array $tokens, string $type): bool
    {
        return in_array($type, array_column($tokens, 'type'), true);
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function longestFirst(array $words): array
    {
        usort($words, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $words;
    }
}
