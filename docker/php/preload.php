<?php

declare(strict_types=1);

// ADR-0009: with ffi.enable=preload, PHP-FPM allows the FFI API only in preloaded code — so crypto-core's binding is
// preloaded here, and nothing else. Without this its constructor throws "FFI API is restricted".
// (The file is absent until `composer install` has run on a fresh dev checkout; php-fpm must still start then.)
$binding = __DIR__.'/../../vendor/venture/crypto-core/bindings/php/VentureCrypto.php';
if (is_file($binding)) {
    require_once $binding;
}
