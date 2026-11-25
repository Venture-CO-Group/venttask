FROM php:8.3-fpm-bookworm

COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip rsync postgresql-client \
 && rm -rf /var/lib/apt/lists/* \
 && install-php-extensions pdo_pgsql pgsql intl zip pcntl posix bcmath opcache redis gd exif

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-venttask.ini

WORKDIR /var/www/html
