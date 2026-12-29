# Webhook worker on Cloud Run (api-platform-integration#455). Build context: this folder.
FROM php:8.4-apache
RUN a2enmod rewrite \
 && sed -ri 's!/var/www/html!/app/public!g' /etc/apache2/sites-available/000-default.conf \
 && sed -ri 's!Listen 80!Listen ${PORT}!; ' /etc/apache2/ports.conf \
 && sed -ri 's!<VirtualHost \*:80>!<VirtualHost *:${PORT}>!' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /app/public>\n  AllowOverride All\n  Require all granted\n</Directory>\n' > /etc/apache2/conf-enabled/app.conf
COPY src /app/src
COPY public /app/public
ENV PORT=8080
