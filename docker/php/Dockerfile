FROM php:8.2-fpm-alpine

RUN apk add --no-cache \
    git curl zip unzip icu-dev libzip-dev oniguruma-dev \
    && docker-php-ext-install pdo pdo_mysql mbstring exif pcntl bcmath intl zip opcache

COPY opcache.ini /usr/local/etc/php/conf.d/opcache.ini

WORKDIR /var/www/html
