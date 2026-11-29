<?php

declare(strict_types=1);

namespace App\Modules\Files\Console;

use App\Modules\Files\Application\Queries\FileStorageStatus;
use App\Modules\Files\Domain\Contracts\FileStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * M6.0 B10: can attachments work on this box? Checks, in the browser's order of needs:
 *   1. the driver and its FILES_S3_* config (and warns about deprecated WASABI_* names);
 *   2. the bucket, with the app's own key (put → stat → delete a tiny probe object);
 *   3. a presigned upload URL, pointing at the PUBLIC endpoint;
 *   4. the bucket's CORS: the browser's preflight from the APP_URL origin, PUT with Content-Type, and GET;
 *   5. the live page's CSP: connect-src (the PUT) and img-src (previews) allow the public endpoint.
 * Each failure says what to do. No key, secret or signed URL is ever printed.
 */
final class CheckFilesCommand extends Command
{
    protected $signature = 'venttask:files:check';

    protected $description = 'Check the file store: driver, config, bucket, presign, CORS from APP_URL, CSP';

    private bool $failed = false;

    public function handle(FileStorage $storage, FileStorageStatus $status): int
    {
        $settings = (array) config('venttask.files.s3');
        $driver = (string) config('venttask.drivers.file_storage');
        $app = self::origin((string) config('app.url'));
        $public = self::origin((string) ($settings['public_endpoint'] ?? $settings['endpoint'] ?? ''));

        foreach ((array) ($settings['deprecated'] ?? []) as $name) {
            $this->warn("! {$name} is deprecated — rename it to its FILES_S3_* name (the FILES_S3_* value wins).");
        }

        if ($driver !== 's3') {
            $this->failCheck('driver', "FILE_STORAGE_DRIVER is '{$driver}': uploads are ".($driver === 'fake' ? 'kept in memory (tests only)' : 'refused').'.', 'Set FILE_STORAGE_DRIVER=s3 with the FILES_S3_* config (a human step in production, HUMAN-QUEUE H3).');

            return $this->finish();
        }
        $this->passCheck('driver', 's3');

        $missing = $status->missing();
        if ($missing !== []) {
            $this->failCheck('config', 'missing: '.implode(', ', $missing), 'Set them in the env (FILES_S3_* only), then run this again.');

            return $this->finish();
        }
        $this->passCheck('config', 'bucket '.$settings['bucket'].', public endpoint '.$public.', path-style '.(($settings['path_style'] ?? false) ? 'on' : 'off'));

        $probe = '_checks/'.Str::lower((string) Str::ulid()).'.txt';
        try {
            $storage->put($probe, 'ok', 'text/plain');
            $stat = $storage->stat($probe);
            $stat !== null
                ? $this->passCheck('bucket', 'put and read work with the app key')
                : $this->failCheck('bucket', 'the probe object was not found after writing it', 'Check the bucket name and the key policy (PutObject, GetObject, DeleteObject).');
        } catch (Throwable $e) {
            $this->failCheck('bucket', class_basename($e).(method_exists($e, 'getAwsErrorCode') ? ' '.$e->getAwsErrorCode() : ''), 'Check FILES_S3_ENDPOINT, FILES_S3_BUCKET, the key pair and its policy.');
        }

        try {
            $upload = $storage->presignUpload($probe, 'text/plain', 2);
            $download = $storage->presignDownload($probe, 'check.txt', 60);
        } catch (Throwable $e) {
            $this->failCheck('presign', class_basename($e), 'Check the FILES_S3_* config.');
            $this->forget($storage, $probe);

            return $this->finish();
        }
        self::origin($upload->url) === $public
            ? $this->passCheck('presign', "upload URLs point at {$public}")
            : $this->failCheck('presign', 'upload URLs point at '.self::origin($upload->url).", not {$public}", 'FILES_S3_PUBLIC_ENDPOINT must be the address browsers reach.');

        $this->preflight($upload->url, 'PUT', $app, 'content-type');
        $this->preflight($download, 'GET', $app, null);
        $this->csp($app, $public);
        $this->forget($storage, $probe);

        return $this->finish();
    }

    /** The probe object goes again (a failed delete is a missing DeleteObject permission). */
    private function forget(FileStorage $storage, string $probe): void
    {
        try {
            $storage->delete($probe);
        } catch (Throwable $e) {
            $this->failCheck('bucket', 'the probe object could not be deleted ('.class_basename($e).')', 'The key policy needs DeleteObject (files are removed from the trash).');
        }
    }

    private function preflight(string $url, string $method, string $origin, ?string $headers): void
    {
        $name = "CORS {$method}";
        try {
            $response = Http::timeout(10)->withHeaders(array_filter([
                'Origin' => $origin,
                'Access-Control-Request-Method' => $method,
                'Access-Control-Request-Headers' => $headers,
            ]))->send('OPTIONS', $url);
        } catch (Throwable $e) {
            $this->failCheck($name, 'no answer from the store ('.class_basename($e).')', 'Check that this box reaches FILES_S3_PUBLIC_ENDPOINT.');

            return;
        }
        $allowOrigin = (string) $response->header('Access-Control-Allow-Origin');
        $allowMethods = strtoupper((string) $response->header('Access-Control-Allow-Methods'));
        $ok = $response->successful() && in_array($allowOrigin, [$origin, '*'], true) && str_contains($allowMethods, $method);
        $ok
            ? $this->passCheck($name, "allowed from {$origin}")
            : $this->failCheck($name, "the preflight from {$origin} is refused (HTTP {$response->status()})", "Add a CORS rule on the bucket: origin {$origin}, methods PUT GET HEAD, header Content-Type.");
    }

    private function csp(string $app, string $public): void
    {
        try {
            $policy = (string) Http::timeout(10)->get(rtrim((string) config('app.url'), '/').'/up')->header('Content-Security-Policy');
        } catch (Throwable $e) {
            $this->failCheck('CSP', "could not read the page at {$app} (".class_basename($e).')', 'Run this where APP_URL is reachable, or check the CSP by hand.');

            return;
        }
        if ($policy === '') {
            $this->failCheck('CSP', 'the page sends no Content-Security-Policy', 'The SecurityHeaders middleware sets it; check that nothing in front strips it.');

            return;
        }
        $lacking = [];
        foreach (['connect-src', 'img-src'] as $directive) {
            preg_match('/(?:^|;)\s*'.$directive.'\s+([^;]*)/', $policy, $m);
            if (! in_array($public, preg_split('/\s+/', trim($m[1] ?? '')) ?: [], true)) {
                $lacking[] = $directive;
            }
        }
        $lacking === []
            ? $this->passCheck('CSP', "connect-src and img-src allow {$public}")
            : $this->failCheck('CSP', implode(' and ', $lacking)." do not allow {$public}", 'The CSP takes the store origin from FILES_S3_PUBLIC_ENDPOINT: set it, then clear the config cache.');
    }

    private function passCheck(string $check, string $detail): void
    {
        $this->line("<info>✓</info> {$check}: {$detail}");
    }

    private function failCheck(string $check, string $detail, string $todo): void
    {
        $this->failed = true;
        $this->line("<error>✗</error> {$check}: {$detail}");
        $this->line("    → {$todo}");
    }

    private function finish(): int
    {
        if ($this->failed) {
            $this->error('File storage is not ready: attachments are refused until the checks above pass.');

            return self::FAILURE;
        }
        $this->info('All file storage checks passed.');

        return self::SUCCESS;
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (! isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
