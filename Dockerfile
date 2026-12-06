FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
        ghostscript \
    && rm -rf /var/lib/apt/lists/*

RUN { \
    echo "upload_max_filesize=50M"; \
    echo "post_max_size=55M"; \
    echo "max_execution_time=120"; \
    echo "memory_limit=256M"; \
} > /usr/local/etc/php/conf.d/app.ini

WORKDIR /var/www/html
COPY . /var/www/html/

EXPOSE 80

CMD ["sh", "-c", "PORT=${PORT:-80}; sed -i \"s/Listen 80/Listen ${PORT}/\" /etc/apache2/ports.conf && sed -i \"s/<VirtualHost \\*:80>/<VirtualHost *:${PORT}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
