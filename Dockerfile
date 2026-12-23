FROM alpine:3 AS css-builder
ARG TAILWIND_VERSION=v3.4.19
WORKDIR /app
ADD https://github.com/tailwindlabs/tailwindcss/releases/download/${TAILWIND_VERSION}/tailwindcss-linux-x64 /usr/local/bin/tailwindcss
RUN chmod +x /usr/local/bin/tailwindcss
COPY tailwind.config.js ./
COPY assets/ ./assets/
COPY templates/ ./templates/
COPY src/ ./src/
RUN tailwindcss -c tailwind.config.js -i ./assets/css/input.css -o /tmp/tailwind.css --minify


FROM dunglas/frankenphp:1-php8.5

RUN install-php-extensions \
    intl \
    pdo \
    pdo_pgsql \
    zip \
    xml \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./

RUN composer install --no-interaction --no-dev --no-autoloader --no-scripts

COPY . .

COPY --from=css-builder /tmp/tailwind.css /app/public/css/tailwind.css

COPY Caddyfile /etc/caddy/Caddyfile

# Safe by default; docker-compose switches back to dev.
ENV APP_ENV=prod

# A failure here must break the build. Only var/ is writable by the application.
RUN composer dump-autoload --no-dev --optimize \
    && composer run-script --no-interaction --no-dev post-install-cmd \
    && chown -R www-data:www-data /app/var

ARG SENTRY_RELEASE=unknown
ENV SENTRY_RELEASE=${SENTRY_RELEASE}

USER www-data

EXPOSE 80 2019

ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
