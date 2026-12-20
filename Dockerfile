ARG PHP=8.2
FROM php:${PHP}-cli
RUN apt-get update && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/* \
    && pecl install redis apcu \
    && docker-php-ext-enable redis apcu \
    && docker-php-ext-install pcntl
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
