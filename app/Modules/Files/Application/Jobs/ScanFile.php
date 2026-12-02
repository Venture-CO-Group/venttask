<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Jobs;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\Events\FileChanged;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Scans a completed upload (spec 9, ventSec): clean → a thumbnail if it is an image; infected → the
 * bytes go to quarantine and nobody can download them; unscanned (ventSec not reachable) →
 * downloadable with a warning, no preview, tried again later (files:rescan).
 */
final class ScanFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const ACTOR = 'system:files';

    public int $tries = 1;

    public function __construct(public readonly string $workspaceId, public readonly string $fileId)
    {
        $this->onQueue('files');
    }

    public function handle(ConnectionInterface $db, WorkspaceScope $scope, FileStorage $storage, MalwareScanner $scanner, AuditLog $audit, Outbox $outbox): void
    {
        $scope->run(WorkspaceContext::scoped(self::ACTOR, $this->workspaceId, 'owner'), function () use ($db, $storage, $scanner, $audit, $outbox): void {
            $file = $db->table('files')->where('id', $this->fileId)->where('upload_status', 'complete')->lockForUpdate()->first();
            if ($file === null || in_array($file->scan_status, ['clean', 'infected'], true)) {
                return;
            }
            try {
                $status = $scanner->scan((string) $file->storage_key);
            } catch (Throwable $e) {
                Log::warning('file_scan_failed', ['event' => 'file_scan_failed', 'workspace_id' => $this->workspaceId, 'file_id' => $this->fileId, 'exception' => $e::class]);
                $status = ScanStatus::Unscanned;
            }
            $changes = ['scan_status' => $status->value, 'scan_attempts' => (int) $file->scan_attempts + 1, 'scanned_at' => now(), 'updated_at' => now()];

            if ($status === ScanStatus::Infected) {
                // Quarantine: the bytes leave the task's key; nobody downloads them (spec 9).
                $quarantine = 'quarantine/'.$file->storage_key;
                $storage->copy((string) $file->storage_key, $quarantine);
                $storage->delete((string) $file->storage_key);
                $changes['storage_key'] = $quarantine;
            } elseif ($status === ScanStatus::Clean) {
                $changes['thumbnail_key'] = $this->thumbnail($storage, $file);
            }
            $db->table('files')->where('id', $this->fileId)->update($changes);
            $audit->record('file.scanned', $this->workspaceId, 'file', $this->fileId, null, ['status' => $status->value], self::ACTOR);
            $outbox->record(new FileChanged('scanned_'.$status->value, $this->workspaceId, trim((string) ($file->task_id ?? '')), $this->fileId, self::ACTOR, postId: trim((string) ($file->post_id ?? '')), docId: trim((string) ($file->doc_id ?? ''))));
        });
    }

    /**
     * Whether the picture may be decoded: its header (read without decoding) declares no more pixels
     * than the limit. A decompression bomb would otherwise take the worker down on every retry.
     */
    public static function decodable(string $bytes): bool
    {
        $size = @getimagesizefromstring($bytes);

        return is_array($size) && $size[0] > 0 && $size[1] > 0
            && (int) config('venttask.files.thumbnail_max_pixels') >= $size[0] * $size[1];
    }

    /** A re-encoded JPEG, at most 640 px: no EXIF, no script, nothing of the original survives. */
    private function thumbnail(FileStorage $storage, object $file): ?string
    {
        if (! in_array($file->mime, (array) config('venttask.files.thumbnail_types'), true) || (int) $file->bytes > (int) config('venttask.files.thumbnail_max_bytes')) {
            return null;
        }
        try {
            $bytes = $storage->get((string) $file->storage_key);
            if (! self::decodable($bytes)) {
                return null;
            }
            $image = @imagecreatefromstring($bytes);
            if ($image === false) {
                return null;
            }
            $width = imagesx($image);
            $height = imagesy($image);
            $scale = min(1, 640 / max($width, $height, 1));
            $thumb = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
            imagedestroy($image);
            if ($thumb === false) {
                return null;
            }
            ob_start();
            imagejpeg($thumb, null, 82);
            $jpeg = (string) ob_get_clean();
            imagedestroy($thumb);
            $key = $file->storage_key.'.thumb.jpg';
            $storage->put($key, $jpeg, 'image/jpeg');

            return $key;
        } catch (Throwable $e) {
            Log::warning('file_thumbnail_failed', ['event' => 'file_thumbnail_failed', 'file_id' => (string) $file->id, 'exception' => $e::class]);

            return null;
        }
    }
}
