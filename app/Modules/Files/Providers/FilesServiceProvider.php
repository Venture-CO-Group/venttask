<?php

declare(strict_types=1);

namespace App\Modules\Files\Providers;

use App\Modules\Files\Console\PurgeFilesCommand;
use App\Modules\Files\Console\RescanFilesCommand;
use App\Modules\Files\Domain\Contracts\FileImports;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\Contracts\TaskFileBytes;
use App\Modules\Files\Infrastructure\DatabaseTaskFileBytes;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Files\Infrastructure\NullMalwareScanner;
use App\Modules\Files\Infrastructure\StorageFileImports;
use App\Modules\Files\Infrastructure\VentSec\VentSecScanner;
use App\Modules\Files\Infrastructure\WasabiS3Storage;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class FilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FileImports::class, StorageFileImports::class);
        $this->app->bind(TaskFileBytes::class, DatabaseTaskFileBytes::class);
        $this->app->singleton(FileStorage::class, function (): FileStorage {
            return match (config('venttask.drivers.file_storage')) {
                // 'off' (no file store yet, H3): uploads are refused before any storage call; the fake
                // stands in only so reading code paths resolve (there is nothing stored to read).
                'fake', 'off' => new FakeFileStorage,
                's3' => WasabiS3Storage::fromConfig(config('venttask.files.s3')),
                default => throw new RuntimeException('Unknown file storage driver: '.config('venttask.drivers.file_storage')),
            };
        });
        $this->app->singleton(MalwareScanner::class, function (): MalwareScanner {
            return match (config('venttask.drivers.malware_scanner')) {
                'null' => new NullMalwareScanner,
                'ventsec' => $this->app->make(VentSecScanner::class),
                default => throw new RuntimeException('Unknown malware scanner driver: '.config('venttask.drivers.malware_scanner')),
            };
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([RescanFilesCommand::class, PurgeFilesCommand::class]);
        }
    }
}
