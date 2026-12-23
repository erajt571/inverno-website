# A stand-in for shared cPanel hosting (run.sh): Apache and PHP-FPM as one ordinary account, no root, no
# FFmpeg, no pcntl, and the process functions disabled. It is a simulation, not evidence about a provider.
FROM php:8.4-fpm-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends apache2 libicu-dev libpng-dev libjpeg62-turbo-dev libwebp-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j3 intl gd exif pdo_mysql \
    && a2enmod -q rewrite ssl headers deflate proxy_fcgi http2 && a2dissite -q 000-default \
    && useradd -m -d /home/account account && chmod 711 /home/account \
    && openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj /CN=shop.test -keyout /etc/ssl/test.key -out /etc/ssl/test.crt 2>/dev/null \
    && rm -rf /var/lib/apt/lists/*
COPY php.ini /usr/local/etc/php/conf.d/zz-host.ini
COPY pool.conf /usr/local/etc/php-fpm.d/zz-account.conf
COPY site.conf /etc/apache2/sites-enabled/site.conf
CMD ["sh", "-c", "php-fpm -D && exec apache2ctl -D FOREGROUND"]
