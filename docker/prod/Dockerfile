# Production images, built ONCE by the Jenkins "Package" stage and tagged with the Git SHA.
# The same tag is deployed to production and used again for a rollback (build once, deploy many).
#
#   docker build -f docker/prod/Dockerfile --target app -t course-registrations-app:<tag> .
#   docker build -f docker/prod/Dockerfile --target web -t course-registrations-web:<tag> .
#
# Two images, one tag:  app = PHP-FPM + code,  web = nginx + public/ (static files)
# Unlike docker/php/Dockerfile (local dev), the code is COPIED in, not bind-mounted.

# ---- base: PHP runtime with the extensions the app needs -------------------------------------
FROM php:8.5-fpm-alpine AS base
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
# Same extensions as dev/CI, plus opcache (compiled PHP kept in memory: faster in production)
RUN install-php-extensions pdo_mysql bcmath intl zip opcache \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
WORKDIR /var/www/html

# ---- vendor: Composer dependencies, production only (no PHPUnit, Pint, Larastan...) ----------
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
# Copy the lock files first, so this layer is cached until the dependencies change
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

# ---- assets: Vite build -> public/build ------------------------------------------------------
FROM node:24-alpine AS assets
WORKDIR /var/www/html
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
# Tailwind scans vendor/ (pagination views, see resources/css/app.css)
COPY --from=vendor /var/www/html/vendor ./vendor
RUN npm run build

# ---- app: what runs in production (PHP-FPM) --------------------------------------------------
FROM base AS app
COPY --from=vendor /var/www/html ./
COPY --from=assets /var/www/html/public/build ./public/build
COPY docker/prod/entrypoint.sh /usr/local/bin/entrypoint.sh
# Same PHP-FPM pool as the dev image (docker/php/Dockerfile): 20 workers instead of 5, so a few
# slow requests cannot make every other user wait (TC03-06, TC03-08). Without this line the
# fix is tested by tests/Stack but never shipped to production.
COPY docker/php/zz-pool.conf /usr/local/etc/php-fpm.d/zz-pool.conf
RUN chmod +x /usr/local/bin/entrypoint.sh \
 && chown -R www-data:www-data storage bootstrap/cache
# Recorded in the image, so `docker inspect` shows which commit is running
# Links the package on ghcr.io to the repository (description, README, and the repo's access rules)
LABEL org.opencontainers.image.source=https://github.com/miftahr-organizations/course-registrations
ARG GIT_COMMIT=unknown
LABEL org.opencontainers.image.revision=$GIT_COMMIT
ENV APP_VERSION=$GIT_COMMIT
ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]

# ---- web: nginx serving public/ and passing PHP requests to the app container ---------------
FROM nginx:1.29-alpine AS web
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html/public /var/www/html/public
# Links the package on ghcr.io to the repository (description, README, and the repo's access rules)
LABEL org.opencontainers.image.source=https://github.com/miftahr-organizations/course-registrations
ARG GIT_COMMIT=unknown
LABEL org.opencontainers.image.revision=$GIT_COMMIT
