<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Domain\MentionRelabel;
use Illuminate\Support\Facades\DB;

/** spec 18 (H33): task descriptions that mention an erased account show "Deleted user" instead of the name. */
final class RelabelErasedInDescriptions
{
    public function __construct(private readonly Messages $messages) {}

    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $label = $this->messages->text((string) config('venttask.fallback_locale', 'en'), 'people.deleted');
        $owner->table('tasks')->whereNotNull('description')->whereRaw('description::text like ?', ['%"id": "'.addcslashes($event->sub, '%_\\').'"%'])
            ->orderBy('id')->chunk(200, function ($rows) use ($owner, $event, $label): void {
                foreach ($rows as $row) {
                    $doc = json_decode((string) $row->description, true);
                    if (! is_array($doc)) {
                        continue;
                    }
                    [$document, $text, $changed] = MentionRelabel::apply($doc, $event->sub, $label);
                    if ($changed) {
                        // Compare-and-set: a description saved meanwhile (a checkpoint) is not overwritten;
                        // the next erasure pass or the save itself carries the relabel then.
                        $owner->table('tasks')->where('id', $row->id)->whereRaw('description = cast(? as jsonb)', [(string) $row->description])
                            ->update(['description' => json_encode($document, JSON_THROW_ON_ERROR), 'description_text' => $text]);
                    }
                }
            });
    }
}
