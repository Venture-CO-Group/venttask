<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Jobs;

use App\Modules\Files\Domain\Contracts\FileStorage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Removes whatever sits under an upload key once its presigned PUT has expired: a late PUT after
 * "complete" lands there, never in the file that was scanned (that one was copied away).
 */
final class ForgetUploadKey implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public readonly string $key)
    {
        $this->onQueue('files');
    }

    public function handle(FileStorage $storage): void
    {
        $storage->delete($this->key);
    }
}
