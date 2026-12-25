FROM php:8.3-fpm

ENV \
    PHP_MEMORY_LIMIT=128M \
    PHP_UPLOAD_MAX_FILESIZE=8M \
    PHP_POST_MAX_SIZE=8M \
    MAX_EXECUTION_TIME=360

WORKDIR /var/www/laravel
RUN apt-get update && apt-get install -y \
        libzip-dev \
        zip \
        libpq-dev \
  && docker-php-ext-install zip pdo pdo_pgsql

RUN echo 'memory_limit = 128M' >> /usr/local/etc/php/conf.d/docker-php-memlimit.ini;
RUN echo 'max_execution_time = 360' >> /usr/local/etc/php/conf.d/docker-php-memlimit.ini;

CMD [ "php-fpm" ]