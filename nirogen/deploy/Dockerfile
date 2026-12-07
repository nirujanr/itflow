# Local development image for the NiroGEN ITFlow build - not for production.
FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends \
      libicu-dev libpng-dev libjpeg-dev libfreetype6-dev libzip-dev libxml2-dev libonig-dev cron \
  && docker-php-ext-configure gd --with-freetype --with-jpeg \
  && docker-php-ext-install mysqli intl gd zip mbstring \
  && a2enmod rewrite headers \
  && apt-get clean
# ITFlow's single cron entry: the dispatcher decides what is due
RUN echo '* * * * * www-data php /var/www/html/cron/cron.php >/dev/null 2>&1' > /etc/cron.d/itflow
CMD ["bash", "-c", "cron && apache2-foreground"]
