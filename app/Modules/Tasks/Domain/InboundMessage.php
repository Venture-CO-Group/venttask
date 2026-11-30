<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use InvalidArgumentException;

/**
 * M6.8 I2: one e-mail as ventMail's inbound webhook delivers it (payload `venttask-inbound/1`, the
 * shape in HUMAN-QUEUE H40). Parsed strictly: anything malformed is refused (422) before any lookup.
 * The body is plain text only — an HTML part is never read (no raw HTML, CLAUDE.md); attachments come
 * base64-encoded, within the count and size limits (config venttask.integrations).
 */
final readonly class InboundMessage
{
    /**
     * @param  list<string>  $recipients  local parts of our recipients (the address tokens), lower-case
     * @param  list<string>  $copied  every To / Cc address, lower-case (cc'd members become followers)
     * @param  list<array{name: string, bytes: string}>  $attachments
     */
    public function __construct(
        public string $deliveryId,
        public ?string $messageId,
        public string $from,
        public array $recipients,
        public array $copied,
        public string $subject,
        public string $text,
        public bool $authenticated,
        public array $attachments,
    ) {}

    /** @param  array<mixed>  $p */
    public static function fromPayload(array $p, string $domain): self
    {
        $id = $p['id'] ?? null;
        if (! is_string($id) || preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) !== 1) {
            throw new InvalidArgumentException('id');
        }
        $from = self::address($p['from'] ?? null) ?? throw new InvalidArgumentException('from');

        $recipients = [];
        $rcpt = $p['envelope']['rcpt_to'] ?? null;
        if (! is_array($rcpt) || ! array_is_list($rcpt) || $rcpt === [] || count($rcpt) > 50) {
            throw new InvalidArgumentException('envelope.rcpt_to');
        }
        foreach ($rcpt as $to) {
            if (! is_string($to)) {
                throw new InvalidArgumentException('envelope.rcpt_to');
            }
            $to = mb_strtolower(trim($to));
            $at = strrpos($to, '@');
            if ($at !== false && substr($to, $at + 1) === mb_strtolower($domain)) {
                $recipients[] = substr($to, 0, $at);
            }
        }

        $copied = [];
        foreach (['to', 'cc'] as $field) {
            $list = $p[$field] ?? [];
            if (! is_array($list) || ! array_is_list($list) || count($list) > 100) {
                throw new InvalidArgumentException($field);
            }
            foreach ($list as $entry) {
                $address = self::address($entry);
                if ($address !== null) {
                    $copied[] = $address;
                }
            }
        }

        $subject = $p['subject'] ?? '';
        $text = $p['text'] ?? '';
        if (! is_string($subject) || ! is_string($text) || mb_check_encoding($subject, 'UTF-8') === false || mb_check_encoding($text, 'UTF-8') === false) {
            throw new InvalidArgumentException('text');
        }
        $messageId = $p['message_id'] ?? null;
        if ($messageId !== null && (! is_string($messageId) || strlen($messageId) > 998)) {
            throw new InvalidArgumentException('message_id');
        }

        return new self(
            deliveryId: $id,
            messageId: $messageId === null || trim($messageId) === '' ? null : trim($messageId),
            from: $from,
            recipients: array_values(array_unique($recipients)),
            copied: array_values(array_unique($copied)),
            subject: $subject,
            text: $text,
            authenticated: self::authenticated($p['authentication'] ?? null),
            attachments: self::attachments($p['attachments'] ?? []),
        );
    }

    /**
     * Spoofing guard: the From domain must be authenticated by ventMail — DMARC pass, or (the domain
     * publishes no DMARC policy) a DKIM signature aligned with the From domain. SPF alone never counts:
     * it proves the envelope, not the From the person sees.
     */
    private static function authenticated(mixed $auth): bool
    {
        if (! is_array($auth)) {
            return false;
        }

        return ($auth['dmarc'] ?? null) === 'pass'
            || (($auth['dmarc'] ?? null) === 'none' && ($auth['dkim'] ?? null) === 'pass' && ($auth['dkim_aligned'] ?? null) === true);
    }

    private static function address(mixed $entry): ?string
    {
        $value = is_array($entry) ? ($entry['address'] ?? null) : $entry;
        if (! is_string($value) || strlen($value) > 254) {
            return null;
        }
        $value = mb_strtolower(trim($value));

        return filter_var($value, FILTER_VALIDATE_EMAIL) === false ? null : $value;
    }

    /** @return list<array{name: string, bytes: string}> */
    private static function attachments(mixed $list): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            throw new InvalidArgumentException('attachments');
        }
        if (count($list) > (int) config('venttask.integrations.inbound_max_attachments')) {
            throw new InvalidArgumentException('attachments.count');
        }
        $max = (int) config('venttask.integrations.inbound_attachment_max_mb') * 1024 * 1024;
        $out = [];
        foreach ($list as $a) {
            if (! is_array($a) || ! is_string($a['filename'] ?? null) || ! is_string($a['content_base64'] ?? null)) {
                throw new InvalidArgumentException('attachments');
            }
            // The encoded size first: nothing oversized is ever decoded into memory.
            if (strlen($a['content_base64']) > intdiv($max * 4, 3) + 4) {
                throw new InvalidArgumentException('attachments.size');
            }
            $bytes = base64_decode($a['content_base64'], true);
            if ($bytes === false || $bytes === '' || strlen($bytes) > $max) {
                throw new InvalidArgumentException('attachments.size');
            }
            // Only a base name: no path, no control characters.
            $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '', basename(str_replace('\\', '/', $a['filename']))) ?? '';
            $out[] = ['name' => mb_substr(trim($name) !== '' ? trim($name) : 'attachment', 0, 255), 'bytes' => $bytes];
        }

        return $out;
    }
}
