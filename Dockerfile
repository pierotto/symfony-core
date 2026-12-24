FROM php:8.5-cli

RUN apt-get update && apt-get install -y --no-install-recommends git libicu-dev unzip && docker-php-ext-install intl && rm -rf /var/lib/apt/lists/*
COPY --from=composer/composer:2-bin /composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/composer
WORKDIR /app
