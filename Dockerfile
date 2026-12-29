FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        fonts-dejavu-core \
        libcurl4-openssl-dev \
        libfreetype-dev \
        libicu-dev \
        libpng-dev \
    && docker-php-ext-configure gd --with-freetype \
    && docker-php-ext-install curl gd intl mysqli \
    && a2enmod rewrite expires headers \
    && sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
    && sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:8080>/' /etc/apache2/sites-available/000-default.conf \
    && groupadd --system hermes \
    && useradd --system --gid hermes --home-dir /var/www/html --shell /usr/sbin/nologin hermes \
    && sed -i 's/^export APACHE_RUN_USER=.*/export APACHE_RUN_USER=hermes/' /etc/apache2/envvars \
    && sed -i 's/^export APACHE_RUN_GROUP=.*/export APACHE_RUN_GROUP=hermes/' /etc/apache2/envvars \
    && chown -R hermes:hermes /var/run/apache2 /var/lock/apache2 /var/log/apache2 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY . .

EXPOSE 8080

USER hermes

# A failed migration stops the start, so that the new code never runs on an old schema.
CMD ["sh", "-c", "php migrate.php && exec apache2-foreground"]
