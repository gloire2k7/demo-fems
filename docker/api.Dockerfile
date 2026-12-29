FROM php:8.2-apache

# PHP extensions used by FEMS: PDO MySQL, GD (QR fallback / FPDF images), Zip (report & order exports)
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpng-dev libjpeg-dev libzip-dev unzip \
 && docker-php-ext-configure gd --with-jpeg \
 && docker-php-ext-install pdo_mysql gd zip \
 && rm -rf /var/lib/apt/lists/*

# Apache: enable .htaccess rewrites
RUN a2enmod rewrite headers \
 && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

RUN { \
      echo 'upload_max_filesize=20M'; \
      echo 'post_max_size=25M'; \
      echo 'memory_limit=256M'; \
      echo 'display_errors=Off'; \
      echo 'log_errors=On'; \
      echo 'error_log=/dev/stderr'; \
    } > /usr/local/etc/php/conf.d/fems.ini

COPY docker/api-entrypoint.sh /usr/local/bin/fems-entrypoint
RUN chmod +x /usr/local/bin/fems-entrypoint

WORKDIR /var/www/html
ENTRYPOINT ["fems-entrypoint"]
CMD ["apache2-foreground"]
