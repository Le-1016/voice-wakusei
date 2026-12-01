FROM php:8.4-apache
RUN apt-get update && apt-get install -y --no-install-recommends libsqlite3-dev fonts-noto-cjk && docker-php-ext-install pdo_sqlite && rm -rf /var/lib/apt/lists/* && mkdir -p /var/lib/kurenai && chown www-data:www-data /var/lib/kurenai
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf
COPY public /var/www/html/public
COPY app /var/www/html/app

# Public file permissions
RUN find /var/www/html/public -type d -exec chmod 755 {} + \
    && find /var/www/html/public -type f -exec chmod 644 {} +

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
       libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j2 gd \
    && rm -rf /var/lib/apt/lists/*

# VOICE_WEB_DEFENSE_V1
COPY deploy/voice-web-defense.conf /etc/apache2/conf-available/voice-web-defense.conf
RUN a2enmod setenvif && a2enconf voice-web-defense && apache2ctl configtest

# VOICE_PHP_SECURITY_V1
COPY deploy/99-voice-security.ini /usr/local/etc/php/conf.d/99-voice-security.ini

# VOICE_APACHE_SECURITY_V1
COPY deploy/voice-apache-security.conf /etc/apache2/conf-available/voice-apache-security.conf
RUN a2enconf voice-apache-security && apache2ctl configtest

COPY licenses /var/www/html/public/licenses
COPY deploy/voice-invite-route.conf /etc/apache2/conf-available/voice-invite-route.conf
RUN a2enmod alias && a2enconf voice-invite-route && apache2ctl configtest

COPY deploy/voice-entrypoint.sh /usr/local/bin/voice-entrypoint.sh
ENTRYPOINT ["/bin/sh", "/usr/local/bin/voice-entrypoint.sh"]
CMD ["apache2-foreground"]
