# ResultHub application image: PHP-FPM serving the PHP app on port 9000.
# Pair it with Nginx (see docker-compose.yml) or any FastCGI-capable web server.
FROM php:8.3-fpm-alpine

# MySQL/MariaDB driver for PDO
RUN docker-php-ext-install pdo_mysql \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# Keep environment variables (DB_HOST, DB_PASS, ...) visible to PHP workers
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-resulthub.conf

# Amazon RDS CA bundle, so the app can connect to RDS over TLS
ADD https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem /etc/ssl/certs/rds-global-bundle.pem
RUN chmod 644 /etc/ssl/certs/rds-global-bundle.pem

# Application code
WORKDIR /var/www/html
COPY --chown=www-data:www-data app/ /var/www/html/

# Defaults (override at runtime)
ENV DB_NAME=resultsdb \
    WORK_FACTOR=60000 \
    SERVER_INFO=hostname

EXPOSE 9000
CMD ["php-fpm"]
