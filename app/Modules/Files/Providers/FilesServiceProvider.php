<?php

declare(strict_types=1);

namespace App\Modules\Files\Providers;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Files\Application\Actions\CloudDriveConnections;
use App\Modules\Files\Application\Actions\ForgetCloudDrive;
use App\Modules\Files\Application\Queries\CloudDriveData;
use App\Modules\Files\Application\Queries\FileData;
use App\Modules\Files\Console\CheckFilesCommand;
use App\Modules\Files\Console\PurgeFilesCommand;
use App\Modules\Files\Console\RescanFilesCommand;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Files\Domain\Contracts\DocFileBytes;
use App\Modules\Files\Domain\Contracts\FileImports;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\FormUploads;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\Contracts\PostFileBytes;
use App\Modules\Files\Domain\Contracts\TaskFileBytes;
use App\Modules\Files\Infrastructure\AttachmentFormUploads;
use App\Modules\Files\Infrastructure\CloudDrive\GoogleDriveLinker;
use App\Modules\Files\Infrastructure\CloudDrive\NullCloudDriveLinker;
use App\Modules\Files\Infrastructure\DatabaseDocFileBytes;
use App\Modules\Files\Infrastructure\DatabasePostFileBytes;
use App\Modules\Files\Infrastructure\DatabaseTaskFileBytes;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Files\Infrastructure\NullMalwareScanner;
use App\Modules\Files\Infrastructure\StorageFileImports;
use App\Modules\Files\Infrastructure\VentSec\VentSecScanner;
use App\Modules\Files\Infrastructure\WasabiS3Storage;
use App\Modules\Platform\Domain\SealedColumn;
use App\Modules\Platform\Domain\SealedColumns;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class FilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ADR-0019: the Google refresh token is a sealed column of the KEK rotation.
        $this->app->resolving(SealedColumns::class, fn (SealedColumns $columns) => $columns->register(new SealedColumn(
            'oauth_connections', 'refresh_token_sealed', ['provider', 'sub'],
            fn (object $row): string => CloudDriveConnections::aad((string) $row->provider, (string) $row->sub, (string) $row->id),
        )));
        $this->app->bind(FileImports::class, StorageFileImports::class);
        $this->app->bind(TaskFileBytes::class, DatabaseTaskFileBytes::class);
        $this->app->bind(PostFileBytes::class, DatabasePostFileBytes::class);
        $this->app->bind(DocFileBytes::class, DatabaseDocFileBytes::class); // M7.2 (c)
        $this->app->bind(FormUploads::class, AttachmentFormUploads::class); // M6.6 E3
        $this->app->singleton(FileStorage::class, function (): FileStorage {
            return match (config('venttask.drivers.file_storage')) {
                // 'off' (no file store yet, H3): uploads are refused before any storage call; the fake
                // stands in only so reading code paths resolve (there is nothing stored to read).
                'fake', 'off' => new FakeFileStorage,
                's3' => $this->s3(),
                default => throw new RuntimeException('Unknown file storage driver: '.config('venttask.drivers.file_storage')),
            };
        });
        // M6.8 G1: Google Drive links — Null until the owner sets Google up (GOOGLE_DRIVE_LIVE, HUMAN-QUEUE H38).
        $this->app->singleton(CloudDriveLinker::class, fn ($app): CloudDriveLinker => config('venttask.drivers.cloud_drive') === 'google'
            ? new GoogleDriveLinker($app->make(Factory::class), (array) config('venttask.google_drive'))
            : new NullCloudDriveLinker);
        $this->app->tag([CloudDriveData::class, FileData::class], 'personal-data');
        $this->app->singleton(MalwareScanner::class, function (): MalwareScanner {
            return match (config('venttask.drivers.malware_scanner')) {
                'null' => new NullMalwareScanner,
                'ventsec' => $this->app->make(VentSecScanner::class),
                default => throw new RuntimeException('Unknown malware scanner driver: '.config('venttask.drivers.malware_scanner')),
            };
        });
    }

    /** The S3 store; a deprecated WASABI_* name in use is logged (once an hour per box), never its value. */
    private function s3(): FileStorage
    {
        $settings = (array) config('venttask.files.s3');
        $deprecated = (array) ($settings['deprecated'] ?? []);
        if ($deprecated !== [] && Cache::add('venttask:files:deprecated-env-warned', true, 3600)) {
            Log::warning('Deprecated file storage env names in use; rename them to FILES_S3_*', ['event' => 'files.deprecated_env', 'names' => $deprecated]);
        }

        /** @var array{endpoint: string|null, public_endpoint: string|null, region: string, bucket: string, key: string|null, secret: string|null, path_style: bool} $settings */
        return WasabiS3Storage::fromConfig($settings);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        // M6.8 G1: a Google grant goes with the account, and with the last membership.
        Event::listen(AccountErased::class, [ForgetCloudDrive::class, 'erased']);
        Event::listen(MemberLeft::class, [ForgetCloudDrive::class, 'left']);

        if (! $this->app->routesAreCached()) {
            $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
        }
        if ($this->app->runningInConsole()) {
            $this->commands([RescanFilesCommand::class, PurgeFilesCommand::class, CheckFilesCommand::class]);
        }
    }
}
