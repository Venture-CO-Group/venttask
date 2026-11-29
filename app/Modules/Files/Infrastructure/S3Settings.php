<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure;

use Closure;

/**
 * The file store's settings from the environment (M6.0 B10): ONE family, FILES_S3_*. The old WASABI_*
 * names (an unused second family until v1.1) are read only as deprecated aliases — a FILES_S3_* value
 * always wins — and are listed under `deprecated`, so the app can warn about them.
 *
 * Called from config/venttask.php (env() lives only there); the result is plain data, config:cache-safe.
 */
final class S3Settings
{
    /** FILES_S3_* name => its deprecated WASABI_* alias. */
    private const ALIASES = [
        'FILES_S3_ENDPOINT' => 'WASABI_ENDPOINT',
        'FILES_S3_PUBLIC_ENDPOINT' => 'WASABI_PUBLIC_ENDPOINT',
        'FILES_S3_REGION' => 'WASABI_REGION',
        'FILES_S3_BUCKET' => 'WASABI_BUCKET',
        'FILES_S3_KEY' => 'WASABI_KEY',
        'FILES_S3_SECRET' => 'WASABI_SECRET',
        'FILES_S3_PATH_STYLE' => 'WASABI_USE_PATH_STYLE',
    ];

    /** What the s3 driver cannot work without (the public endpoint falls back to the endpoint). */
    private const REQUIRED = ['endpoint' => 'FILES_S3_ENDPOINT', 'bucket' => 'FILES_S3_BUCKET', 'key' => 'FILES_S3_KEY', 'secret' => 'FILES_S3_SECRET'];

    /**
     * @param  Closure(string): mixed  $env
     * @return array{endpoint: string|null, public_endpoint: string|null, region: string, bucket: string|null, key: string|null, secret: string|null, path_style: bool, deprecated: list<string>}
     */
    public static function fromEnv(Closure $env): array
    {
        $deprecated = [];
        $read = function (string $name) use ($env, &$deprecated): mixed {
            $alias = self::ALIASES[$name];
            if (self::filled($env($alias))) {
                $deprecated[] = $alias;
            }
            $value = $env($name);

            return self::filled($value) ? $value : (self::filled($env($alias)) ? $env($alias) : null);
        };
        $string = fn (string $name): ?string => ($v = $read($name)) === null ? null : (string) $v;
        $pathStyle = $read('FILES_S3_PATH_STYLE');

        $settings = [
            'endpoint' => $string('FILES_S3_ENDPOINT'),             // the app's own calls (inside the network)
            'public_endpoint' => $string('FILES_S3_PUBLIC_ENDPOINT'), // what presigned URLs point browsers at
            'region' => $string('FILES_S3_REGION') ?? 'eu-central-2',
            'bucket' => $string('FILES_S3_BUCKET'),
            'key' => $string('FILES_S3_KEY'),
            'secret' => $string('FILES_S3_SECRET'),
            'path_style' => $pathStyle === null ? true : filter_var($pathStyle, FILTER_VALIDATE_BOOLEAN),
            'deprecated' => [],
        ];
        $settings['deprecated'] = array_values(array_intersect(self::ALIASES, $deprecated));

        return $settings;
    }

    /**
     * The FILES_S3_* names the s3 driver still needs.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    public static function missing(array $settings): array
    {
        $missing = [];
        foreach (self::REQUIRED as $key => $name) {
            if (! self::filled($settings[$key] ?? null)) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    private static function filled(mixed $value): bool
    {
        return $value !== null && $value !== '' && $value !== false;
    }
}
