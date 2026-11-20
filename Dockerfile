# One image, two roles (see docker-compose.yml):
#   app       - HTTP API served by FrankenPHP (Caddy + PHP)
#   scheduler - runs "php artisan schedule:work", which triggers the collector
FROM dunglas/frankenphp:1-php8.4 AS base

RUN install-php-extensions pdo_pgsql intl zip opcache pcntl

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

ENV COMPOSER_ALLOW_SUPERUSER=1

# Install dependencies first so this layer is cached while code changes.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY . .
RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint

EXPOSE 8000
ENTRYPOINT ["entrypoint"]
CMD ["frankenphp", "php-server", "--root", "public/", "--listen", ":8000"]

# Development/test image: adds dev dependencies (PHPUnit, Pint).
FROM base AS dev
RUN composer install --no-interaction --prefer-dist
