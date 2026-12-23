# Debian, not Alpine: on a Windows bind mount an Alpine PHP loses files when a
# directory listing is rewound, so Symfony does not find every class in src/.
FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        libicu-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install \
        intl \
        pdo_mysql \
        zip \
    && rm -rf /var/lib/apt/lists/*

# As in the composer image used before: no memory limit for the console.
RUN echo 'memory_limit=-1' > /usr/local/etc/php/conf.d/memory.ini

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Its own cache folder: var/cache is shared with the host, and clearing it there
# while the scheduler builds its container stopped the scheduler.
ENV APP_CACHE_DIR=/tmp/tpfwb-cache

WORKDIR /app

COPY docker/scheduler/entrypoint.sh /usr/local/bin/tpfwb-scheduler-entrypoint

RUN chmod +x /usr/local/bin/tpfwb-scheduler-entrypoint

ENTRYPOINT ["/usr/local/bin/tpfwb-scheduler-entrypoint"]
