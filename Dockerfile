FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        curl \
        default-mysql-client \
        libcurl4-openssl-dev \
        libicu-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libwebp-dev \
        libzip-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" bcmath mysqli pdo_mysql mbstring intl gd zip \
    && a2enmod rewrite headers expires \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

WORKDIR /var/www/html
COPY . /var/www/html
RUN mkdir -p storage/cache storage/logs storage/backups storage/reports public/uploads \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/public/uploads

COPY scripts/docker-entrypoint.sh /usr/local/bin/order-karo-entrypoint
RUN chmod 0755 /usr/local/bin/order-karo-entrypoint

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -f http://127.0.0.1/health || exit 1

ENTRYPOINT ["order-karo-entrypoint"]
