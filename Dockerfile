# Stage 1: Install Composer dependencies
FROM composer:2 AS builder

WORKDIR /app
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-interaction --optimize-autoloader --ignore-platform-reqs

# Stage 2: Minimal Alpine runtime
FROM alpine:3.24.4

RUN apk add --no-cache \
    ca-certificates \
    php85 \
    php85-ctype \
    php85-curl \
    php85-iconv \
    php85-mbstring \
    php85-openssl \
    php85-pcntl \
    php85-posix \
    && update-ca-certificates \
    && ln -sf /usr/bin/php85 /usr/bin/php

WORKDIR /app

COPY --from=builder /app/vendor ./vendor
COPY composer.json bot.php languages.php ./
COPY src ./src
COPY assets ./assets

RUN mkdir -p /data && touch /tmp/bot_heartbeat

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD sh -c 'test $(( $(date +%s) - $(stat -c %Y /tmp/bot_heartbeat) )) -lt 120'

CMD ["php", "/app/bot.php"]