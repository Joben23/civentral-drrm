FROM php:8.2-apache AS php-runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libcurl4-openssl-dev \
        libonig-dev \
        libpng-dev \
        libzip-dev \
    && docker-php-ext-install -j$(nproc) \
        curl \
        gd \
        mbstring \
        pdo_mysql \
        zip \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

FROM php-runtime AS composer-dependencies

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /build
COPY composer.json composer.lock ./

RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --optimize-autoloader \
    --prefer-dist \
    && composer check-platform-reqs --no-dev

FROM php-runtime

COPY docker/apache-civentral.conf /etc/apache2/conf-available/civentral.conf
COPY docker/php-staging.ini /usr/local/etc/php/conf.d/zz-civentral-staging.ini

RUN a2enconf civentral

WORKDIR /var/www/html

COPY . /var/www/html/
COPY --from=composer-dependencies /build/vendor /var/www/html/vendor

EXPOSE 80
