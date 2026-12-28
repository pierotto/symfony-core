FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git libheif-plugin-aomenc libicu-dev libmagickwand-dev unzip \
    && docker-php-ext-install intl mysqli pdo_mysql \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && rm -rf /var/lib/apt/lists/* /tmp/pear
COPY --from=composer/composer:2-bin /composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/composer
WORKDIR /app
