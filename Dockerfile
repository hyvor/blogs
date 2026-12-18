###################################################
# Alias for deppendencies
FROM node:26-alpine AS node
FROM composer:2.11.4 AS composer
FROM dunglas/frankenphp:1.14.2-php8.5.14 AS frankenphp

###################################################
################  FRONTEND STAGES  ################
###################################################

###################################################
FROM node AS frontend-base
WORKDIR /app/frontend
# install dependencies
COPY frontend/package.json frontend/package-lock.json \
    frontend/svelte.config.js \
    frontend/vite.config.ts \
    frontend/.prettier* \
    frontend/tsconfig.json /app/frontend/
# copy code
COPY frontend/src /app/frontend/src
COPY frontend/static /app/frontend/static

###################################################
FROM frontend-base AS frontend-dev
COPY docs /app/docs
EXPOSE 36201
RUN npm install
CMD npm run dev

###################################################
FROM frontend-base AS frontend-prod
# build the frontend (docs removed)
RUN  rm -rf "src/routes/(docs)" \
    && npm install \
    && npm run build \
    && find . -maxdepth 1 -not -name build -not -name . -exec rm -rf {} \;


###################################################
################  BACKEND STAGES  #################
###################################################


###################################################
FROM frankenphp AS backend-base

WORKDIR /app/backend

# install php and dependencies
# install supervisor
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
RUN install-php-extensions bcmath intl pcntl zip pdo_pgsql imagick opcache apcu && \
    apt update && apt install -y supervisor && \
    rm -rf /var/lib/apt/lists/*

###################################################
FROM backend-base AS backend-dev

# pcov for debugging
RUN install-php-extensions pcov
COPY symfony/composer.json symfony/composer.lock ./
RUN composer install --no-interaction

# set up code and install composer packages
COPY symfony /app/backend/
COPY meta/dev/php.dev.ini /usr/local/etc/php/conf.d/app.ini
COPY meta/dev/supervisord.dev.conf /etc/supervisor/conf.d/supervisord.conf
COPY meta/dev/Caddyfile.dev /etc/caddy/Caddyfile
COPY meta/dev/run.dev /app/run

EXPOSE 80
CMD ["/app/run"]

###################################################
FROM backend-base AS final

ARG APP_VERSION=0.0.0
ENV APP_VERSION=${APP_VERSION}

# copy files
COPY symfony ./
COPY --from=frontend-prod /app/frontend/build /app/static

# install composer
# create chef user
# set ownership for all runtime-writable directories
# - /app/backend/var: symfony cache
# - /app/media: media uploads
# - /data: caddy data (certs, etc)
# - /config: caddy config
# - /run: supervisor socket
RUN composer install --no-interaction --no-dev --optimize-autoloader --classmap-authoritative && \
    composer clear-cache && \
    rm /usr/local/bin/composer && \
    useradd --system --home-dir /var/www --create-home --shell /usr/sbin/nologin chef && \
    mkdir -p /app/backend/var /app/media /data /config /run && \
    chown -R chef:chef /app/backend/var /app/media /data /config /run

# copy configs
COPY meta/image/Caddyfile /etc/caddy/Caddyfile
COPY meta/image/php.ini /usr/local/etc/php/conf.d/app.ini
COPY meta/image/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY meta/image/run /app/run

USER chef

HEALTHCHECK --interval=30s --timeout=5s --start-period=5s CMD curl -f http://localhost:8081/api/health || exit 1

EXPOSE 80
EXPOSE 443

CMD ["/app/run"]
