FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git libavif-dev libheif-plugin-aomenc libheif-plugin-x265 libicu-dev libjpeg62-turbo-dev libmagickwand-dev libpng-dev libwebp-dev unzip \
    && docker-php-ext-configure gd --with-avif --with-jpeg --with-webp \
    && docker-php-ext-install gd intl \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && rm -rf /var/lib/apt/lists/* /tmp/pear
COPY --from=composer/composer:2-bin /composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/composer
WORKDIR /app
