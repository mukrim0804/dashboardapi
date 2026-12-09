# syntax=docker/dockerfile:1

# Stage 1: Install production PHP dependencies
FROM composer:2 AS vendor

WORKDIR /app

COPY composer.json composer.lock ./

RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts

# Stage 2: Production PHP-FPM runtime (non-root)
FROM php:8.3-fpm-alpine AS app

LABEL org.opencontainers.image.title="Nusantara Weather API" \
      org.opencontainers.image.description="Laravel 13 Weather Public API Dashboard (PostgreSQL 16 / MySQL 8 + Redis 7)"

RUN set -eux; \
    apk add --no-cache \
        bash \
        curl \
        icu-libs \
        libpq \
        oniguruma; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        icu-dev \
        linux-headers \
        oniguruma-dev \
        postgresql-dev; \
    docker-php-ext-install -j"$(nproc)" \
        bcmath \
        intl \
        mbstring \
        opcache \
        pdo_mysql \
        pdo_pgsql; \
    pecl install redis < /dev/null; \
    docker-php-ext-enable redis; \
    apk del --no-network .build-deps; \
    rm -rf /tmp/pear /var/cache/apk/*

# Configure PHP and PHP-FPM for non-root execution (UID 1000)
RUN addgroup -g 1000 -S appuser \
    && adduser -u 1000 -S -G appuser -h /home/appuser appuser \
    && sed -i '/^user =/d; /^group =/d' /usr/local/etc/php-fpm.d/www.conf

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-app.ini
COPY docker/php/zz-app.conf /usr/local/etc/php-fpm.d/zz-app.conf

WORKDIR /var/www/html

COPY --chown=appuser:appuser . .
COPY --from=vendor --chown=appuser:appuser /app/vendor ./vendor

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/entrypoint.sh \
    && chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R appuser:appuser /var/www/html/storage /var/www/html/bootstrap/cache

USER appuser

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]
