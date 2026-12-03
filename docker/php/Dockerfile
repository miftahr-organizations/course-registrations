# PHP-FPM image for LOCAL DEVELOPMENT. The source code is bind-mounted by compose.yaml.
# A production image (code copied in, multi-stage, tagged with the Git SHA)
# comes later, in the Packaging stage.
FROM php:8.5-fpm-alpine

# Helper that installs PHP extensions with their system libraries.
# https://github.com/mlocati/docker-php-extension-installer
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/

# pdo_mysql: MySQL driver. bcmath: exact decimal math (GPA).
# intl, zip: commonly needed by Laravel packages.
RUN install-php-extensions pdo_mysql bcmath intl zip

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# More PHP-FPM workers than the image default of 5, so a few slow requests (e.g. waiting for a
# section lock on registration day) cannot make every other user wait (TC03-06, TC03-08).
COPY docker/php/zz-pool.conf /usr/local/etc/php-fpm.d/zz-pool.conf

COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /var/www/html

ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]
