# syntax=docker/dockerfile:1

# ---------------------------------------------------------------- base
FROM php:8.3-fpm-bookworm AS base

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip rsync postgresql-client \
 && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions pdo_pgsql pgsql intl zip pcntl posix bcmath opcache redis gd exif

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-venttask.ini

WORKDIR /var/www/html

# ---------------------------------------------------------------- dev (source is bind-mounted)
FROM base AS dev

# ---------------------------------------------------------------- vendor (no dev deps)
FROM base AS vendor
COPY composer.json composer.lock ./
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH \
    composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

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
USER www-data
CMD ["php-fpm"]
