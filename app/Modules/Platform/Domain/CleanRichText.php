<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

/** Allowlisted Tiptap JSON, its plain text (search, previews), who it mentions and which tasks it links. */
final readonly class CleanRichText
{
    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $mentions  subs, each once, in order
     * @param  list<string>  $taskRefs  linked task ids (M6.2 T9), each once, in order
     */
    public function __construct(
        public array $document,
        public string $text,
        public array $mentions,
        public array $taskRefs = [],
    ) {}
}
