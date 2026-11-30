# syntax=docker/dockerfile:1

# ---------------------------------------------------------------------------
# ONNX Runtime: the shared library from the official onnxruntime wheel
# (onnxruntime/capi/libonnxruntime.so.*), for the architecture being built.
# ---------------------------------------------------------------------------
FROM python:3.12-slim AS onnxruntime

ARG ONNXRUNTIME_VERSION=1.32.0

RUN pip download --quiet --no-deps --only-binary=:all: "onnxruntime==${ONNXRUNTIME_VERSION}" -d /tmp/wheel \
    && mkdir -p /opt/onnxruntime \
    && python -c "import glob, zipfile; z = zipfile.ZipFile(glob.glob('/tmp/wheel/*.whl')[0]); name = next(n for n in z.namelist() if n.startswith('onnxruntime/capi/libonnxruntime.so')); open('/opt/onnxruntime/libonnxruntime.so', 'wb').write(z.read(name))"

# ---------------------------------------------------------------------------
# Base: PHP 8.5 CLI with GD (PNG, JPEG, WebP), EXIF and FFI enabled.
# ---------------------------------------------------------------------------
FROM php:8.5-cli AS base

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libffi-dev \
        libicu-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libwebp-dev \
        libsqlite3-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" ffi exif intl gd pdo_sqlite zip pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY docker/php.ini /usr/local/etc/php/conf.d/khcr.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# ---------------------------------------------------------------------------
# Vendor: production Composer dependencies (scripts run later, in the final image).
# ---------------------------------------------------------------------------
FROM base AS vendor

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

# ---------------------------------------------------------------------------
# Assets: Vite + Tailwind build (fonts are downloaded and self-hosted here).
# ---------------------------------------------------------------------------
FROM node:22-bookworm-slim AS assets

WORKDIR /var/www/html

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY vite.config.js ./
COPY resources ./resources
COPY --from=vendor /var/www/html/vendor ./vendor
RUN npm run build

# ---------------------------------------------------------------------------
# App: the final image, run as a non-root user.
# ---------------------------------------------------------------------------
FROM base AS app

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    PHP_CLI_SERVER_WORKERS=4 \
    HCR_ONNXRUNTIME_LIB=/opt/onnxruntime/libonnxruntime.so \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/data/database.sqlite

COPY --from=onnxruntime /opt/onnxruntime /opt/onnxruntime
COPY --from=vendor /var/www/html/vendor ./vendor
COPY . .
COPY --from=assets /var/www/html/public/build ./public/build

RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && useradd --create-home --uid 1000 app \
    && mkdir -p /data storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && chown -R app:app /data storage bootstrap/cache \
    && chmod +x docker/entrypoint.sh

USER app

EXPOSE 8000

ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
