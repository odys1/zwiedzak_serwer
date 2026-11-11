FROM php:8.3-cli

RUN docker-php-ext-install pdo_mysql

WORKDIR /app
COPY . /app

EXPOSE 3000
CMD ["php", "-S", "0.0.0.0:3000", "-t", "public", "php/router.php"]
