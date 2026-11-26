FROM alpine:3.24@sha256:71e9b7bae160ba167fa17414401b94cbcdaf3c32feeab9298bd794a2a0614c35

# Setup document root
WORKDIR /app/www

ARG PHP_APK_VERSION=8.5.13-r0
ARG SWOOLE_VERSION=6.2.6
ARG SWOOLE_SHA256=5f9e31ae884013932890560db8242d39fc00f586fe642c54e9b76aba6833f013
ARG SSH2_APK_VERSION=1.5.0-r0
ARG NGINX_APK_VERSION=1.31.10-r1
ENV PHP_INI_DIR=/etc/php85

RUN set -eux; \
    apk add --no-cache \
      bash \
      curl \
      ca-certificates \
      openssl \
      supervisor \
      php85=${PHP_APK_VERSION} \
      php85-fpm=${PHP_APK_VERSION} \
      php85-ctype=${PHP_APK_VERSION} \
      php85-curl=${PHP_APK_VERSION} \
      php85-dom=${PHP_APK_VERSION} \
      php85-fileinfo=${PHP_APK_VERSION} \
      php85-ftp=${PHP_APK_VERSION} \
      php85-gd=${PHP_APK_VERSION} \
      php85-gettext=${PHP_APK_VERSION} \
      php85-iconv=${PHP_APK_VERSION} \
      php85-intl=${PHP_APK_VERSION} \
      php85-mbstring=${PHP_APK_VERSION} \
      php85-mysqli=${PHP_APK_VERSION} \
      php85-openssl=${PHP_APK_VERSION} \
      php85-pcntl=${PHP_APK_VERSION} \
      php85-pdo=${PHP_APK_VERSION} \
      php85-pdo_mysql=${PHP_APK_VERSION} \
      php85-pdo_sqlite=${PHP_APK_VERSION} \
      php85-phar=${PHP_APK_VERSION} \
      php85-posix=${PHP_APK_VERSION} \
      php85-session=${PHP_APK_VERSION} \
      php85-simplexml=${PHP_APK_VERSION} \
      php85-sockets=${PHP_APK_VERSION} \
      php85-sodium=${PHP_APK_VERSION} \
      php85-tokenizer=${PHP_APK_VERSION} \
      php85-xml=${PHP_APK_VERSION} \
      php85-xmlreader=${PHP_APK_VERSION} \
      php85-xmlwriter=${PHP_APK_VERSION} \
      php85-zip=${PHP_APK_VERSION} \
      php85-pecl-brotli \
      php85-pecl-ssh2=${SSH2_APK_VERSION}; \
    curl --fail --silent --show-error --location --retry 3 \
      https://nginx.org/keys/nginx_signing.rsa.pub -o /tmp/nginx_signing.rsa.pub; \
    printf '%s  %s\n' \
      'e09fa32f0a0eab2b879ccbbc4d0e4fb9751486eedda75e35fac65802cc9faa266425edf83e261137a2f4d16281ce2c1a5f4502930fe75154723da014214f0655' \
      /tmp/nginx_signing.rsa.pub | sha512sum -c -; \
    mv /tmp/nginx_signing.rsa.pub /etc/apk/keys/; \
    printf '%s\n' '@nginx https://nginx.org/packages/mainline/alpine/v3.24/main' >> /etc/apk/repositories; \
    apk add --no-cache "nginx@nginx=${NGINX_APK_VERSION}"; \
    ln -sf /usr/bin/php85 /usr/local/bin/php; \
    php --version; \
    rm -rf /var/cache/apk/* /tmp/*

# Default Docker seccomp blocks io_uring during hooked timer/file operations.
RUN set -eux; \
    apk add --no-cache --virtual .swoole-build-deps \
      php85-dev=${PHP_APK_VERSION} \
      autoconf \
      build-base \
      pax-utils nghttp2-dev linux-headers \
      pkgconf \
      pcre2-dev \
      openssl-dev \
      curl-dev \
      c-ares-dev \
      brotli-dev \
      zstd-dev \
      zlib-dev; \
    curl -fsSL --retry 3 "https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz" -o /tmp/swoole.tgz; \
    echo "${SWOOLE_SHA256}  /tmp/swoole.tgz" | sha256sum -c -; \
    mkdir -p /usr/src/swoole; \
    tar -xzf /tmp/swoole.tgz -C /usr/src/swoole --strip-components=1; \
    cd /usr/src/swoole; \
    phpize85; \
    ./configure \
      --with-php-config=/usr/bin/php-config85 \
      --disable-iouring --with-openssl-dir=/usr --with-nghttp2-dir=/usr \
      --enable-sockets \
      --enable-mysqlnd \
      --enable-swoole-curl \
      --enable-cares \
      --enable-brotli \
      --enable-zstd; \
    make -j2; \
    make install; \
    strip --strip-unneeded /usr/lib/php85/modules/swoole.so; \
    echo 'extension=swoole' > ${PHP_INI_DIR}/conf.d/50_swoole.ini; \
    runDeps="$(scanelf --needed --nobanner --format '%n#p' /usr/lib/php85/modules/swoole.so | tr ',' '\n' | sort -u | awk '{ print "so:" $1 }')"; \
    apk add --no-cache --virtual .swoole-rundeps $runDeps; \
    cd /; \
    apk del --no-cache .swoole-build-deps; \
    rm -rf /usr/src/swoole /tmp/swoole.tgz /var/cache/apk/* /tmp/*; \
    php --ri swoole

# Remove default server definition
RUN rm -f /etc/nginx/http.d/default.conf /etc/nginx/conf.d/default.conf

# Configure nginx - http
COPY .github/docker/config/nginx.conf /etc/nginx/nginx.conf

# Configure PHP-FPM
COPY .github/docker/config/fpm-pool.conf ${PHP_INI_DIR}/php-fpm.d/www.conf
COPY .github/docker/config/php.ini ${PHP_INI_DIR}/conf.d/custom.ini

# Configure supervisord
COPY .github/docker/config/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Install composer
RUN wget https://getcomposer.org/download/latest-stable/composer.phar -O /usr/local/bin/composer && chmod +x /usr/local/bin/composer

# 先单独安装依赖，源码变动时可复用依赖层缓存
COPY composer.json composer.lock /usr/src/www/
RUN composer install -d /usr/src/www --no-interaction --no-dev --no-autoloader --no-scripts --no-cache

# Add application（使用本仓库源码构建）
COPY . /usr/src/www
COPY .github/docker/verify-runtime.php /tmp/dnsmgr-verify-runtime.php
RUN composer dump-autoload -d /usr/src/www --no-dev --optimize --no-interaction \
    && DNSMGR_RUNTIME_APP_ROOT=/usr/src/www php /tmp/dnsmgr-verify-runtime.php \
    && rm /tmp/dnsmgr-verify-runtime.php \
    && rm -rf /usr/src/www/.github /usr/src/www/.git /usr/src/www/tests /usr/local/bin/composer

RUN adduser -D -s /sbin/nologin -g www www \
    && mkdir -p /var/lib/nginx /var/cache/nginx \
    && chown -R www:www /usr/src/www /var/lib/nginx /var/cache/nginx /var/log/nginx

# crontab
RUN echo "* * * * * cd /app/www && /usr/local/bin/php think certtask" | crontab -u www -

COPY .github/docker/config/run_tasks.sh /app/run_tasks.sh
RUN chmod +x /app/run_tasks.sh

# copy entrypoint script
COPY .github/docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh
ENTRYPOINT ["sh", "/entrypoint.sh"]

# Expose the port nginx is reachable on
EXPOSE 80

# Let supervisord start nginx & php-fpm
CMD ["/bin/sh", "-c", "/usr/sbin/crond && exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf"]

STOPSIGNAL SIGTERM

# Configure a healthcheck to validate that everything is up&running
HEALTHCHECK --timeout=10s CMD curl --silent --fail http://127.0.0.1/fpm-ping || exit 1
