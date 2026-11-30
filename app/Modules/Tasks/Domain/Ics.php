<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * M6.8 I1: an iCalendar (RFC 5545) document, written line by line. TEXT values are escaped
 * (backslash, semicolon, comma, line breaks; 3.3.11), control characters dropped, and every content
 * line is folded at 75 octets without splitting a UTF-8 character (3.1); lines end in CRLF.
 */
final class Ics
{
    /** @var list<string> */
    private array $lines = [];

    public function line(string $name, string $value): self
    {
        $this->lines[] = self::fold($name.':'.$value);

        return $this;
    }

    public function text(string $name, string $value): self
    {
        return $this->line($name, self::escape($value));
    }

    /** An all-day value (VALUE=DATE, 3.3.4): the calendar day itself, no time, no zone. */
    public function date(string $name, string $ymd): self
    {
        return $this->line($name.';VALUE=DATE', str_replace('-', '', $ymd));
    }

    /** A moment, always in UTC ("Z", 3.3.5 form 2). */
    public function utc(string $name, DateTimeInterface $at): self
    {
        return $this->line($name, DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z'));
    }

    public function render(): string
    {
        return implode("\r\n", $this->lines)."\r\n";
    }

    public static function escape(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        // Control characters other than the line break have no place in TEXT (3.3.11).
        $value = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $value) ?? '';

        return strtr($value, ['\\' => '\\\\', ';' => '\;', ',' => '\,', "\n" => '\n']);
    }

    /** Folds a content line into chunks of at most 75 octets; continuation lines start with a space. */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = [];
        $current = '';
        $limit = 75;
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $out[] = $current;
                $current = '';
                $limit = 74; // the leading space of a continuation line counts
            }
            $current .= $char;
        }
        $out[] = $current;

        return implode("\r\n ", $out);
    }
}
