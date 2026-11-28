<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention (spec 18): notifications — with their delivery rows and the comment excerpts they
 * carry — live 90 days. Runs as the owner role: every workspace at once, outside any scope.
 */
final class PruneNotificationsCommand extends Command
{
    public const DAYS = 90;

    protected $signature = 'notifications:prune';

    protected $description = 'Delete notifications (and their deliveries) older than 90 days';

    public function handle(): int
    {
        $owner = DB::connection('pgsql_owner');
        $before = now()->subDays(self::DAYS);

        $deliveries = $owner->table('notification_deliveries')->where('created_at', '<', $before)->delete();
        $notifications = $owner->table('notifications')->where('created_at', '<', $before)->delete();

        $this->line("notifications: {$notifications} deleted, deliveries: {$deliveries} deleted");

        return self::SUCCESS;
    }
}
