FROM php:8.5-apache

RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libicu-dev \
    libzip-dev \
    && docker-php-ext-install \
    pdo_mysql \
    intl \
    zip \
    && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite \
    && printf 'variables_order=EGPCS\n' > "$PHP_INI_DIR/conf.d/lots-environment.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
