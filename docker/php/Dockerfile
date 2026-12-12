# The packages of Alpine have everything we need, so there's nothing to compile
FROM alpine:3.24 AS base

RUN apk add --no-cache composer ffmpeg git openssl su-exec tzdata vips vips-heif \
        php85 php85-fpm php85-ctype php85-curl php85-dom php85-ffi php85-fileinfo php85-iconv php85-intl php85-mbstring \
        php85-openssl php85-pcntl php85-pdo_pgsql php85-pecl-apcu php85-pecl-msgpack php85-pecl-redis \
        php85-phar php85-posix php85-session php85-simplexml php85-sodium php85-tokenizer php85-xml php85-xmlreader php85-xmlwriter \
    && ln -sf php85 /usr/bin/php \
    && adduser -S -D -H -u 82 -h /var/www/social -s /sbin/nologin -G www-data www-data \
    && rm /etc/php85/php-fpm.d/www.conf

COPY php.ini /etc/php85/conf.d/99_social.ini
COPY php-fpm.conf /etc/php85/php-fpm.d/social.conf
COPY entrypoint.sh /usr/local/bin/social

ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/composer
WORKDIR /var/www/social
ENTRYPOINT ["social"]

# With what is needed to run the tests, see docker/tooling
FROM base AS tooling
RUN apk add --no-cache openssh-client-default php85-gd php85-pecl-pcov runuser sshpass

# With everything inside, for docker/image/compose.yaml. It's published by .github/workflows/docker.yml
# docker build --build-context code-source=. --target release docker/php
FROM --platform=$BUILDPLATFORM base AS code
COPY --from=code-source bin/console bin/install_plugins.sh bin/
COPY --from=code-source dist/common/vendor.sh dist/common/
COPY --from=code-source composer.json composer.lock social.yaml .env ./
COPY --from=code-source components components
COPY --from=code-source config config
COPY --from=code-source extlib extlib
COPY --from=code-source migrations migrations
COPY --from=code-source plugins plugins
COPY --from=code-source public public
COPY --from=code-source src src
COPY --from=code-source templates templates
COPY --from=code-source translations translations
RUN dist/common/vendor.sh \
    && rm -r dist \
    && find . -name .git -prune -exec rm -rf {} + \
    && chmod -R u=rwX,go=rX . \
    # What changes goes in the volume
    && ln -s /data/env .env.local \
    && ln -s /data/social.local.yaml social.local.yaml \
    && ln -s /data/var var \
    && ln -s /data/file file

FROM base AS release
RUN apk add --no-cache nginx && mkdir /data
COPY nginx.conf /etc/nginx/nginx.conf
COPY --from=code /var/www/social /var/www/social
ENV APP_ENV=prod SOCIAL_DATA=/data
VOLUME /data
EXPOSE 80

FROM base
