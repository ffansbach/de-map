# syntax=docker/dockerfile:1
# Map and parser in one container (docs/docker.md). Built by GitHub Actions and published as
# ghcr.io/ffansbach/de-map. Everything that changes lives in the volume /data.

FROM php:8.4-cli AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-autoloader --no-scripts
COPY src ./src
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

FROM php:8.4-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends tini \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install -j"$(nproc)" mysqli opcache \
    && a2enmod rewrite

WORKDIR /app
COPY --from=vendor /app/vendor ./vendor
COPY bin ./bin
COPY config ./config
COPY schema ./schema
COPY src ./src
COPY public-admin ./public-admin
COPY web ./web
COPY docker ./docker
COPY composer.json fixedCommunities.php ./

# The upload receiver is not needed here: the parser writes to the map directly (local publisher).
RUN set -eux; \
    rm -rf web/cache web/upload.php web/upload.config.example.php web/config.php_example.php web/config.php config/*.local.json; \
    ln -s /data/cache web/cache; \
    ln -s /data/var var; \
    cp docker/config.php web/config.php; \
    cp docker/apache.conf /etc/apache2/sites-available/000-default.conf; \
    cp docker/php.ini "$PHP_INI_DIR/conf.d/zz-freifunk-karte.ini"; \
    install -m 755 docker/ffk-parse /usr/local/bin/ffk-parse; \
    install -m 755 docker/entrypoint.sh /usr/local/bin/ffk-entrypoint; \
    mkdir -p /data; \
    chown www-data:www-data /data config

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS -o /dev/null http://127.0.0.1/ || exit 1

ENTRYPOINT ["tini", "--", "ffk-entrypoint"]
CMD ["apache2-foreground"]
