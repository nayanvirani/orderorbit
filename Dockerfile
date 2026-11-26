# Production image for Railway (web and worker services). Replaces Railpack, whose PHP install
# step depends on a plugin repository that no longer exists (github.com/jdx/vfox-php).
# FrankenPHP (Caddy) with PHP 8.5, app in /app. Pinned to an exact PHP release (8.5.12 includes the
# 21 Oct 2026 fixes for CVE-2026-109618 and CVE-2026-109619) so a cached base image can't keep an
# older PHP. Dependabot opens a pull request when a newer image is published.
FROM dunglas/frankenphp:1.13.2-php8.5.12

# pg_dump for Super admin › Database backups, from PostgreSQL's own repository so it is at least
# as new as the database server (Debian's client can be older and would refuse to dump).
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip postgresql-common ca-certificates \
    && /usr/share/postgresql-common/pgdg/apt.postgresql.org.sh -y \
    && apt-get install -y --no-install-recommends postgresql-client \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_pgsql opcache zip pcntl gd \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'memory_limit=512M\nupload_max_filesize=100M\npost_max_size=110M\nexpose_php=Off\n' > "$PHP_INI_DIR/conf.d/zz-orderorbit.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY . .

RUN composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

COPY docker/Caddyfile /Caddyfile
COPY docker/start-container.sh /start-container.sh
RUN chmod +x /start-container.sh

ENV SERVER_NAME=:80
CMD ["/start-container.sh"]
