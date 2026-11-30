# CI image for the Jenkins pipeline (Jenkinsfile): the same tools as the GitHub Actions setup
# (.github/actions/setup-php-app + setup-node), baked into one image so every build is identical.
#   PHP 8.5 + pdo_mysql, bcmath, intl, zip  |  Composer 2  |  Node 24
FROM php:8.5-cli

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql bcmath intl zip \
 && apt-get update \
 && apt-get install -y --no-install-recommends git unzip \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# The official image has no php.ini, so PHP falls back to memory_limit=128M and PHPStan crashes.
# 1G is enough for PHPStan, but still a cap: "unlimited" (-1) let a build exhaust the small
# Jenkins host and the kernel killed Jenkins (out of memory).
RUN echo 'memory_limit=1G' > "$PHP_INI_DIR/conf.d/ci.ini"

# Node 24 (same major version as local development and ci.yml)
COPY --from=node:24-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:24-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# Jenkins runs the container as its own user (uid 1000), which has no home directory here.
# These directories are writable by any user. The Jenkinsfile mounts named volumes on the
# cache directories, so downloads are reused between builds (like actions/cache).
ENV HOME=/tmp/home \
    COMPOSER_HOME=/tmp/composer \
    COMPOSER_CACHE_DIR=/tmp/composer-cache \
    npm_config_cache=/tmp/npm-cache
RUN mkdir -p /tmp/home /tmp/composer /tmp/composer-cache /tmp/npm-cache \
 && chmod 1777 /tmp/home /tmp/composer /tmp/composer-cache /tmp/npm-cache
