<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Domain\MentionRelabel;
use Illuminate\Support\Facades\DB;

/**
 * spec 18 (H33): comments that mention an erased account show "Deleted user" instead of the name —
 * and so do project posts, docs and their versions (M6.6 E1, E2; a reply to a post is a comment) and
 * project status updates (M6.3; they have no body_text column).
 */
final class RelabelErasedMentions
{
    public function __construct(private readonly Messages $messages) {}

    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $label = $this->messages->text((string) config('venttask.fallback_locale', 'en'), 'people.deleted');
        foreach (['comments' => true, 'project_posts' => true, 'project_docs' => true, 'project_doc_versions' => false, 'project_status_updates' => false] as $table => $hasText) {
            $owner->table($table)->whereRaw('body::text like ?', ['%"id": "'.addcslashes($event->sub, '%_\\').'"%'])
                ->orderBy('id')->chunk(200, function ($rows) use ($owner, $event, $label, $table, $hasText): void {
                    foreach ($rows as $row) {
                        $doc = json_decode((string) $row->body, true);
                        if (! is_array($doc)) {
                            continue;
                        }
                        [$document, $text, $changed] = MentionRelabel::apply($doc, $event->sub, $label, page: in_array($table, ['project_docs', 'project_doc_versions'], true));
                        if ($changed) {
                            $owner->table($table)->where('id', $row->id)->update(['body' => json_encode($document, JSON_THROW_ON_ERROR), ...($hasText ? ['body_text' => $text] : [])]);
                        }
                    }
                });
        }
    }
}
