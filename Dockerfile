FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends mupdf-tools libicu-dev \
    && docker-php-ext-install pdo_mysql intl \
    && a2enmod rewrite \
    && sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
    && printf 'Timeout 180\n' > /etc/apache2/conf-available/maxbot-timeout.conf \
    && a2enconf maxbot-timeout \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY docker/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
COPY . /var/www/html

RUN mkdir -p logs && chown -R www-data:www-data logs

EXPOSE 80
