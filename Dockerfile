FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libcurl4-openssl-dev libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_pgsql curl gd opcache \
    && a2enmod rewrite deflate expires headers \
    && rm -rf /var/lib/apt/lists/*

# Tune PHP OPcache and realpath cache for production single-container performance
RUN { \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=128'; \
        echo 'opcache.interned_strings_buffer=16'; \
        echo 'opcache.max_accelerated_files=4000'; \
        echo 'opcache.validate_timestamps=0'; \
        echo 'opcache.save_comments=1'; \
        echo 'realpath_cache_size=4096K'; \
        echo 'realpath_cache_ttl=600'; \
    } > /usr/local/etc/php/conf.d/opcache-prod.ini

WORKDIR /var/www/html
COPY . /var/www/html/

RUN mkdir -p /var/www/html/uploads/products \
    && mkdir -p /var/www/html/uploads/verification \
    && mkdir -p /tmp/procast_super_sess \
    && chown -R www-data:www-data /var/www/html/uploads /tmp/procast_super_sess

EXPOSE 80

# Render supplies PORT at runtime (normally 10000). Apache must listen on
# that port for Render's health checks and proxy to reach the container.
# AllowOverride All is set for the entire /var/www/html tree so that
# platform-admin/.htaccess (and root .htaccess) are both honoured.
CMD ["sh", "-c", "PORT=\"${PORT:-10000}\"; sed -i \"s/^Listen 80$/Listen ${PORT}/\" /etc/apache2/ports.conf; sed -i \"s#<VirtualHost \\*:80>#<VirtualHost *:${PORT}>\\n<Directory /var/www/html>\\nAllowOverride All\\nRequire all granted\\n</Directory>#\" /etc/apache2/sites-available/000-default.conf; exec apache2-foreground"]
