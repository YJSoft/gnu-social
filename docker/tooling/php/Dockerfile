FROM gsocial/php

WORKDIR /var/www/social

RUN apk update \
    && apk add --no-cache $PHPIZE_DEPS runuser \
    && pecl install pcov \
    && docker-php-ext-enable pcov

RUN apk add --no-cache openssh sshpass
