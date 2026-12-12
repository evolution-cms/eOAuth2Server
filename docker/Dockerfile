FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends git unzip libzip-dev libpng-dev libicu-dev \
    && docker-php-ext-install zip gd intl pdo_mysql \
    && a2enmod rewrite \
    && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
    && printf 'SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1\n' > /etc/apache2/conf-enabled/oauth.conf \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN git init /tmp/evo \
    && git -C /tmp/evo fetch --depth 1 https://github.com/evolution-cms/evolution.git 500d221e4f9a0a565043a08299270f95af4358f7 \
    && git -C /tmp/evo checkout --detach FETCH_HEAD \
    && cp -a /tmp/evo/. /var/www/html/ \
    && rm -rf /tmp/evo \
    && cd /var/www/html/core \
    && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
