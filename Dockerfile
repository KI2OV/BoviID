# BoviID local evaluation image (jury/demo).
# Production runs on the hosting stack, see README "Деплой" - do not use this image there.
FROM php:8.3-apache

# .htaccess uses RewriteEngine; the stock image ships with AllowOverride None,
# so the vhost override below (docker/apache/000-default.conf) enables it.
RUN a2enmod rewrite

# PDO MySQL driver (mbstring ships built with the official image).
RUN docker-php-ext-install pdo_mysql

# PHP limits for the chunked Excel import (1000-row JSON POSTs, no file upload).
COPY docker/php.ini /usr/local/etc/php/conf.d/docker.ini

# Vhost: app served at the web root.
COPY docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf

# The application. .htaccess travels with it; .env and config.php are excluded
# via .dockerignore - config.php is generated at container start from env vars.
COPY . /var/www/html/
RUN rm -f /var/www/html/index.html \
    && chown -R www-data:www-data /var/www/html

COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 80
ENTRYPOINT ["/entrypoint.sh"]
