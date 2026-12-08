# CRM (Version 1.0), PHP edition. Ubuntu 24.04 with Apache, PHP 8.3, Imagick, and Node.js for the compression helper.
FROM ubuntu:24.04

ENV DEBIAN_FRONTEND=noninteractive \
    TZ=Asia/Kuala_Lumpur \
    PHP_CLI=/usr/bin/php

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      apache2 libapache2-mod-php8.3 php8.3-cli php8.3-gd php8.3-curl php8.3-xml \
      php8.3-mbstring php8.3-zip php-imagick ca-certificates nodejs npm \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite

WORKDIR /var/www/crm
COPY . .

# Browser helper for compression (Playwright and Chromium)
RUN cd bin && npm install --omit=dev \
 && npx playwright install --with-deps chromium

# Data and job folders must be writable by Apache. Mount them as volumes so they survive rebuilds.
RUN mkdir -p data jobs && chown -R www-data:www-data data jobs \
 && cp deploy/apache-site.conf /etc/apache2/sites-available/000-default.conf \
 && cp deploy/php.ini /etc/php/8.3/apache2/conf.d/99-crm.ini \
 && cp deploy/php.ini /etc/php/8.3/cli/conf.d/99-crm.ini

VOLUME ["/var/www/crm/data", "/var/www/crm/jobs"]
EXPOSE 80
CMD ["apache2ctl", "-D", "FOREGROUND"]
