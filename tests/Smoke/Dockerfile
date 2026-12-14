# osTicket from its official release ZIP, for the smoke test (tests/Smoke).
# The plugin is not copied in: compose.yml mounts the working tree.
ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-apache

ARG OSTICKET_VERSION=1.18.5
ARG OSTICKET_SHA256=f4babd1a60e83710a3e5b78ac2c53ab48b5d84ff1a0b73722a20269ede89f27b

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates curl unzip \
        libfreetype6-dev libicu-dev libjpeg62-turbo-dev libpng-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" gd intl mysqli zip \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

RUN curl -fsSL --retry 3 --retry-connrefused -o /tmp/osticket.zip \
        "https://github.com/osTicket/osTicket/releases/download/v${OSTICKET_VERSION}/osTicket-v${OSTICKET_VERSION}.zip" \
    && echo "${OSTICKET_SHA256}  /tmp/osticket.zip" | sha256sum -c - \
    && unzip -q /tmp/osticket.zip 'upload/*' -d /tmp/osticket \
    && cp -a /tmp/osticket/upload/. /var/www/html/ \
    && cp /var/www/html/include/ost-sampleconfig.php /var/www/html/include/ost-config.php \
    && mkdir -p /var/smoke \
    && chown -R www-data:www-data /var/www/html /var/smoke \
    && rm -rf /tmp/osticket /tmp/osticket.zip

# osTicket's api/.htaccess sends /api/ requests to api/http.php
COPY apache-osticket.conf /etc/apache2/conf-enabled/osticket.conf

WORKDIR /var/www/html
