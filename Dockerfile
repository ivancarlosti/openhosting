# OpenHosting test/development image.
# Production installs use install.sh on the host, never this image.
FROM php:8.5-cli-bookworm

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=-1 \
    PHP_MEMORY_LIMIT=512M

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      git unzip libonig-dev libzip-dev libsqlite3-dev default-mysql-client \
      nginx-light shellcheck \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql pdo_sqlite mbstring zip \
 && apt-get clean \
 && rm -rf /var/lib/apt/lists/*
# nginx-light and shellcheck are included so the image can validate rendered
# vhosts and lint install.sh without extra tooling.

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app

COPY composer.json composer.lock* ./
RUN composer install --no-interaction --no-scripts --prefer-dist || composer update --no-interaction --no-scripts --prefer-dist

COPY . /app

CMD ["php", "-v"]
