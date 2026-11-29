<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Domain\MentionRelabel;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33): comments that mention an erased account show "Deleted user" instead of the name. */
final class RelabelErasedMentions
{
    public function __construct(private readonly Messages $messages) {}

    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $label = $this->messages->text((string) config('venttask.fallback_locale', 'en'), 'people.deleted');
        $owner->table('comments')->whereRaw('body::text like ?', ['%"id": "'.addcslashes($event->sub, '%_\\').'"%'])
            ->orderBy('id')->chunk(200, function ($rows) use ($owner, $event, $label): void {
                foreach ($rows as $row) {
                    $doc = json_decode((string) $row->body, true);
                    if (! is_array($doc)) {
                        continue;
                    }
                    [$document, $text, $changed] = MentionRelabel::apply($doc, $event->sub, $label);
                    if ($changed) {
                        $owner->table('comments')->where('id', $row->id)->update(['body' => json_encode($document, JSON_THROW_ON_ERROR), 'body_text' => $text]);
                    }
                }
            });
    }
}
