<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Files\Domain\Contracts\TaskFileBytes;
use Illuminate\Database\ConnectionInterface;

/**
 * Removes tasks for good, with everything under them (subtasks go by cascade — they are counted
 * here so that nothing is left behind): their attachments' bytes are released first, then the
 * rows. Call inside the transaction that decided these tasks may go.
 */
final class HardDeleteTasks
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskFileBytes $files,
    ) {}

    /**
     * @param  list<string>  $taskIds
     * @return list<string> every task that was removed (the given ones and their descendants)
     */
    public function handle(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $all = array_map(fn (object $r): string => trim((string) $r->id), $this->db->select(
            'with recursive tree(id) as (
                 select id from tasks where id = any(?::char(26)[])
                 union
                 select c.id from tasks c join tree t on c.parent_id = t.id
             ) select id from tree',
            ['{'.implode(',', $taskIds).'}'],
        ));
        $this->files->release($all);
        foreach (array_chunk($all, 1000) as $chunk) {
            $this->db->table('tasks')->whereIn('id', $chunk)->delete();
        }

        return $all;
    }
}
