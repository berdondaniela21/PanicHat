FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql && sed -i "s/AllowOverride None/AllowOverride All/" /etc/apache2/apache2.conf
# the site lives at the web root, so BASE_URL is empty (see docker-compose.yml)
COPY . /var/www/html/
RUN mkdir -p /var/www/html/uploads /var/www/html/backups \
 && chown -R www-data:www-data /var/www/html/uploads /var/www/html/backups
