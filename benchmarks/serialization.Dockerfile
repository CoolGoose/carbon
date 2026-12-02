FROM php:8.6-cli

RUN apt-get update -qq \
    && apt-get install -y --no-install-recommends libonig-dev unzip \
    && docker-php-ext-install mbstring

COPY --from=composer:latest /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
