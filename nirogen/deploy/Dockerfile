# NiroGEN ITFlow - local DEVELOPMENT image. Not for production.
# Serves ITFlow over HTTPS with a self-signed certificate made at build time, so ITFlow's
# HTTPS-only default ($config_https_only = TRUE) stays on - nothing is bypassed.
FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends \
      libicu-dev libpng-dev libjpeg-dev libfreetype6-dev libzip-dev libxml2-dev libonig-dev cron openssl git \
  && docker-php-ext-configure gd --with-freetype --with-jpeg \
  && docker-php-ext-install mysqli intl gd zip mbstring \
  && a2enmod rewrite headers ssl \
  && apt-get clean

# Local certificate for https://localhost:8443 - the browser will warn once; see nirogen/deploy/README.md
RUN openssl req -x509 -nodes -newkey rsa:2048 -days 825 \
      -subj "/CN=localhost/O=NiroGEN ITFlow DEV" \
      -addext "subjectAltName=DNS:localhost,DNS:itflow.localhost,IP:127.0.0.1" \
      -keyout /etc/ssl/private/itflow-dev.key -out /etc/ssl/certs/itflow-dev.crt
COPY apache-dev.conf /etc/apache2/sites-available/000-default.conf

# The working copy is mounted from the host, owned by another user: let git (update check) read it
RUN git config --system --add safe.directory /var/www/html

# ITFlow's single cron entry: the dispatcher decides what is due
RUN echo '* * * * * www-data /usr/local/bin/php /var/www/html/cron/cron.php >/dev/null 2>&1' > /etc/cron.d/itflow
CMD ["bash", "-c", "cron && apache2-foreground"]
