FROM php:8.3-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-install pdo_mysql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY public/.user.ini /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

COPY . /app

EXPOSE 3000
CMD ["php", "-S", "0.0.0.0:3000", "-t", "public", "php/router.php"]
