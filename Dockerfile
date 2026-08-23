###############################################################################
# PHP-FPM Image for Laravel Development
#
# WHY this image choice:
# - php:8.4-fpm-alpine gives us the smallest possible image (~80MB vs ~400MB for debian-based)
# - Alpine ships with busybox "ash", so we install bash explicitly for script compatibility
# - FPM (FastCGI Process Manager) is needed because Nginx doesn't process PHP itself;
#   it sends PHP requests to FPM over port 9000
###############################################################################

# ── Stage 1: Build Composer ──────────────────────────────────────────────────
FROM composer:2 AS composer

# ── Stage 2: Build Node ─────────────────────────────────────────────────────
FROM node:22-alpine AS node

# ── Stage 3: Final Image ────────────────────────────────────────────────────
# PHP 8.4 is required by Laravel 13 (>= 8.4.1)
FROM php:8.4-fpm-alpine

LABEL maintainer="Laravel Dev Environment"
LABEL description="PHP 8.4 FPM for Laravel local development"

# ── Install system packages (runtime libs + tools) ───────────────────────────
# These are installed WITHOUT --virtual so they persist after build-deps removal.
# Runtime libs (icu-libs, libpng, etc.) are needed at RUNTIME by the PHP extensions.
# Tools (git, curl, etc.) are needed by Composer and artisan.
RUN apk update && apk add --no-cache \
    bash \
    bash-completion \
    git \
    curl \
    unzip \
    supervisor \
    icu-libs \
    libpng \
    libjpeg-turbo \
    freetype \
    libzip \
    oniguruma \
    libxml2 \
    zlib \
    && rm -rf /var/cache/apk/*

# ── Install development headers (temporary, removed after compilation) ───────
# The --virtual flag groups these packages so they can be removed in one shot.
# These .h files are only needed during docker-php-ext-install, not at runtime.
RUN apk add --no-cache --virtual .build-deps \
    $PHPIZE_DEPS \
    icu-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libzip-dev \
    oniguruma-dev \
    zlib-dev \
    libxml2-dev \
    linux-headers

# ── Install PHP extensions ───────────────────────────────────────────────────
RUN docker-php-ext-configure gd \
        --with-freetype \
        --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        mbstring \
        xml \
        zip \
        gd \
        exif \
        bcmath \
        intl

# Install Redis extension via PECL, then remove build-only dependencies
RUN pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps

# ── Install Composer (from multi-stage build) ────────────────────────────────
COPY --from=composer /usr/bin/composer /usr/bin/composer

# ── Install Node.js (from multi-stage build) ────────────────────────────────
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# ── PHP configuration ────────────────────────────────────────────────────────
COPY php.ini /usr/local/etc/php/conf.d/laravel-dev.ini

# ── Working directory ────────────────────────────────────────────────────────
WORKDIR /var/www/html

# ── PHP-FPM pool configuration ──────────────────────────────────────────────
RUN echo "listen = 0.0.0.0:9000" > /usr/local/etc/php-fpm.d/zz-docker.conf \
    && echo "; By default, all clients are allowed when using a TCP socket." >> /usr/local/etc/php-fpm.d/zz-docker.conf \
    && echo "pm = dynamic" >> /usr/local/etc/php-fpm.d/zz-docker.conf \
    && echo "pm.max_children = 20" >> /usr/local/etc/php-fpm.d/zz-docker.conf \
    && echo "pm.start_servers = 5" >> /usr/local/etc/php-fpm.d/zz-docker.conf \
    && echo "pm.min_spare_servers = 3" >> /usr/local/etc/php-fpm.d/zz-docker.conf \
    && echo "pm.max_spare_servers = 10" >> /usr/local/etc/php-fpm.d/zz-docker.conf \
    && echo "pm.max_requests = 500" >> /usr/local/etc/php-fpm.d/zz-docker.conf

# ── Health check ─────────────────────────────────────────────────────────────
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD pgrep -x php-fpm > /dev/null || exit 1

EXPOSE 9000

CMD ["php-fpm", "--nodaemonize"]
