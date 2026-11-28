# syntax=docker/dockerfile:1

# ---------------------------------------------------------------- crypto-core (source build, non-amd64 only)
# ADR-0009/0010. No release asset exists for glibc arm64; this builds the very same pinned tag (commit checked against
# infra/crypto-core/COMMIT) in the digest-pinned toolchain image. On amd64 (CI, production) the stage does nothing and
# the runtime takes the checksum-verified release asset. The GitHub token is the composer_auth BuildKit secret.
FROM rust:1.98.1-bookworm@sha256:93ce27a88655056a51dbdd8f5f2d7ddc071c7b0070fb288a37b5a285fc83971e AS crypto-core
ARG TARGETARCH
COPY infra/crypto-core /pin
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    mkdir -p /out \
    && if [ "$TARGETARCH" != "amd64" ]; then \
         token="$(printf '%s' "$COMPOSER_AUTH" | sed -nE 's/.*"github\.com" *: *"([A-Za-z0-9_]+)".*/\1/p')" \
         && { [ -n "$token" ] || { echo "crypto-core: no GitHub token in the composer_auth secret" >&2; exit 1; }; } \
         && GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=http.extraHeader \
            GIT_CONFIG_VALUE_0="Authorization: Basic $(printf 'x-access-token:%s' "$token" | base64 | tr -d '\n')" \
            git clone --quiet --depth 1 --branch "$(cat /pin/VERSION)" https://github.com/Venture-CO-Group/venture-crypto-core.git /src \
         && [ "$(git -C /src rev-parse HEAD)" = "$(cat /pin/COMMIT)" ] \
         && cd /src && cargo build --release --locked --features ffi \
         && cp target/release/libventure_crypto_core.so /out/; \
       fi

# ---------------------------------------------------------------- base
FROM php:8.3-fpm-bookworm AS base
ARG TARGETARCH

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip rsync postgresql-client \
 && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions pdo_pgsql pgsql intl zip pcntl posix bcmath opcache redis gd exif ffi

# ADR-0009/0010: @venture/crypto-core: on amd64 the pinned release (tag + SHA-256 in infra/crypto-core), verified;
# elsewhere the same tag built from source above. Root-owned, read-only, fixed path. The token never lands in a layer.
COPY infra/crypto-core /opt/crypto-core
COPY --from=crypto-core /out /opt/crypto-core/built
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    if [ "$TARGETARCH" = "amd64" ]; then \
      apt-get update && apt-get install -y --no-install-recommends curl ca-certificates \
      && /opt/crypto-core/fetch.sh libventure_crypto_core-linux-x86_64-gnu.so /usr/local/lib/libventure_crypto_core.so \
      && apt-get purge -y curl && apt-get autoremove -y && rm -r /var/lib/apt/lists/* \
      && echo release > /opt/crypto-core/SOURCE; \
    else \
      install -m 0444 /opt/crypto-core/built/libventure_crypto_core.so /usr/local/lib/libventure_crypto_core.so \
      && echo built > /opt/crypto-core/SOURCE; \
    fi
ENV CRYPTO_CORE_LIBRARY=/usr/local/lib/libventure_crypto_core.so

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-venttask.ini

WORKDIR /var/www/html

# ---------------------------------------------------------------- dev (source is bind-mounted)
FROM base AS dev

# ---------------------------------------------------------------- vendor (no dev deps)
FROM base AS vendor
COPY composer.json composer.lock ./
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader \
    --ignore-platform-req=ext-ffi

# ---------------------------------------------------------------- assets
FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json .npmrc ./
RUN --mount=type=secret,id=node_auth_token,env=NODE_AUTH_TOKEN \
    npm ci --no-audit --no-fund
COPY vite.config.ts tsconfig.json ./
COPY resources ./resources
COPY lang ./lang
RUN npx vite build

# ---------------------------------------------------------------- prod (GHCR image)
FROM base AS prod
ENV APP_ENV=production \
    APP_DEBUG=false
COPY docker/php/php.prod.ini /usr/local/etc/php/conf.d/zz-venttask-prod.ini
COPY --chown=www-data:www-data . .
COPY --from=vendor --chown=www-data:www-data /var/www/html/vendor ./vendor
COPY --from=assets --chown=www-data:www-data /app/public/build ./public/build
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
 && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views \
             storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache
COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint
USER www-data
ENTRYPOINT ["entrypoint"]
CMD ["php-fpm"]
