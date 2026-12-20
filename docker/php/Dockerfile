FROM php:8.5-apache

RUN apt-get update \
	&& apt-get install -y --no-install-recommends git unzip libicu-dev libzip-dev \
	&& docker-php-ext-install -j"$(nproc)" pdo_mysql intl zip \
	&& pecl install xdebug \
	&& docker-php-ext-enable xdebug \
	&& a2enmod rewrite \
	&& rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/zz-app.ini

ENV APACHE_DOCUMENT_ROOT=/var/www/html/www
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
	&& sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

COPY entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

WORKDIR /var/www/html
ENTRYPOINT ["app-entrypoint"]
CMD ["apache2-foreground"]
