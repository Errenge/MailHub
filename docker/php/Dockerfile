FROM php:8.4-fpm-alpine

RUN apk add --no-cache \
        icu-dev \
        libpq-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" \
        intl \
        opcache \
        pdo_pgsql \
        pgsql \
        zip \
    && rm -rf /var/cache/apk/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY mailhub.ini /usr/local/etc/php/conf.d/zz-mailhub.ini

WORKDIR /app
