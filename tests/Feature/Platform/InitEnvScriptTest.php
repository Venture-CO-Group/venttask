<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/*
 * M6.0 B10: deploy/init-env.sh wrote FILE_STORAGE_DRIVER=off even with storage keys at hand, so every
 * upload was refused in production. With FILES_S3_KEY / FILES_S3_SECRET in secrets.env it writes the s3
 * driver and the Wasabi config (one env family); without them it stays off — and prints no value.
 */
function initEnv(array $secrets): array
{
    $dir = sys_get_temp_dir().'/venttask-init-env-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/db.env", "DB_HOST=pg\nDB_PORT=5432\nDB_DATABASE=venttask\nDB_USERNAME=owner\nDB_PASSWORD=ownerpw\n");
    File::put("{$dir}/db-venttask_app.env", "DB_USERNAME=app\nDB_PASSWORD=apppw\n");
    $required = ['VENTSSO_ADMIN_CLIENT_ID', 'VENTSSO_ADMIN_CLIENT_SECRET', 'VENTSSO_WEBHOOK_SECRET', 'VENTSEC_CLIENT_ID', 'VENTSEC_CLIENT_SECRET', 'VENTSEC_INGEST_HMAC_SECRET', 'VENTMAIL_API_KEY', 'VENTMAIL_BASE_URL', 'VENTMAIL_FROM', 'VENTCOOKIE_DOMAIN_TOKEN', 'VENTCOOKIE_LOADER_SRC', 'VENTCOOKIE_LOADER_SRI'];
    $lines = array_map(fn ($k) => "{$k}=x", $required);
    foreach ($secrets as $k => $v) {
        $lines[] = "{$k}={$v}";
    }
    File::put("{$dir}/secrets.env", implode("\n", $lines)."\n");

    $result = Process::env(['APP_DIR' => $dir])->run(['bash', base_path('deploy/init-env.sh')]);
    $env = File::exists("{$dir}/.env") ? File::get("{$dir}/.env") : '';
    File::deleteDirectory($dir);

    return [$result, $env];
}

it('writes the s3 driver and the FILES_S3_* family when the keys are in secrets.env', function () {
    [$result, $env] = initEnv(['FILES_S3_KEY' => 'AKIDTEST', 'FILES_S3_SECRET' => 'wasabi-secret']);

    expect($result->successful())->toBeTrue()
        ->and($env)->toContain("FILE_STORAGE_DRIVER=s3\n")
        ->and($env)->toContain("FILES_S3_ENDPOINT=https://s3.eu-central-2.wasabisys.com\n")
        ->and($env)->toContain("FILES_S3_PUBLIC_ENDPOINT=https://s3.eu-central-2.wasabisys.com\n")
        ->and($env)->toContain("FILES_S3_REGION=eu-central-2\n")
        ->and($env)->toContain("FILES_S3_BUCKET=venttask-prod\n")
        ->and($env)->toContain("FILES_S3_PATH_STYLE=true\n")
        ->and($env)->toContain("FILES_S3_KEY=AKIDTEST\n")
        ->and($env)->toContain("FILES_S3_SECRET=wasabi-secret\n")
        ->and($env)->not->toContain('WASABI_')
        ->and($result->output().$result->errorOutput())->not->toContain('wasabi-secret');
});

it('stays off without the keys', function () {
    [$result, $env] = initEnv([]);

    expect($result->successful())->toBeTrue()
        ->and($env)->toContain("FILE_STORAGE_DRIVER=off\n")
        ->and($env)->not->toContain('FILES_S3_KEY');
});
