# syntax=docker/dockerfile:1
# Production image for The Naija Mirror: PHP-FPM + Nginx (serversideup/php, unprivileged www-data, port 8080).
# The same image runs the web app, the queue worker and the scheduler (see deploy/docker-compose.yml).
ARG PHP_VERSION=8.4

# ---- base: runtime + PHP extensions the app needs (gd with WebP/AVIF, intl, exif, bcmath) ----
FROM serversideup/php:${PHP_VERSION}-fpm-nginx AS base
USER root
ENV IPE_GD_WITHAVIF=1
RUN install-php-extensions intl gd exif bcmath
# FFmpeg converts newsroom videos to web MP4 (App\Services\Media\Ffmpeg, run by the video-worker service).
RUN apt-get update \
 && apt-get install -y --no-install-recommends ffmpeg \
 && rm -rf /var/lib/apt/lists/*
USER www-data

# ---- vendor: production Composer dependencies, checked against the real runtime's extensions ----
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_HOME=/tmp/composer
WORKDIR /var/www/html
COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
COPY --chown=www-data:www-data . .
RUN composer dump-autoload --no-dev --optimize --no-scripts \
 && mkdir -p storage/app/public storage/app/private storage/framework/cache/data \
             storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && php artisan package:discover --ansi \
 && rm -f public/storage && ln -s ../storage/app/public public/storage

# ---- production ----
FROM base AS production
ARG ASSET_VERSION=dev
ARG VCS_REF=unknown
LABEL org.opencontainers.image.source="https://github.com/ejikezebedee/naija-mirror" \
      org.opencontainers.image.revision="${VCS_REF}" \
      org.opencontainers.image.title="The Naija Mirror"
ENV ASSET_VERSION=${ASSET_VERSION} \
    APP_ENV=production \
    APP_DEBUG=false \
    SSL_MODE=off \
    PHP_OPCACHE_ENABLE=1 \
    PHP_MEMORY_LIMIT=256M \
    PHP_UPLOAD_MAX_FILE_SIZE=16M \
    PHP_POST_MAX_SIZE=20M \
    NGINX_CLIENT_MAX_BODY_SIZE=20M \
    PHP_MAX_EXECUTION_TIME=300 \
    HEALTHCHECK_PATH=/up \
    AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION=false
WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html
# Security headers come from the app; replace the base image's conflicting nginx defaults (see the file).
COPY --chown=root:root deploy/nginx/security.conf /etc/nginx/server-opts.d/security.conf
