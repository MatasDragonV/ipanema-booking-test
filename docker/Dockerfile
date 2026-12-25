FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize

FROM php:8.4-fpm-alpine AS app
RUN apk add --no-cache icu-libs libpq \
 && apk add --no-cache --virtual .build icu-dev postgresql-dev \
 && docker-php-ext-install intl pdo_pgsql pcntl opcache \
 && apk del .build
WORKDIR /app
COPY --from=vendor /app /app
ENV APP_ENV=prod APP_DEBUG=0
RUN mkdir -p var && chown -R www-data:www-data var
USER www-data

FROM nginx:1-alpine AS web
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY public /app/public
