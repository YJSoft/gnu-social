#!/bin/sh

if echo "${DOCKER}" | grep -Fq '"php"'; then
    PHP_ADDRESS='php:9000'
else
    PHP_ADDRESS="host.docker.internal:${PHP_PORT}"
fi

cat <<EOF
    nginx:
        image: nginx:stable-alpine
        restart: always
        # Reload it from time to time, as the certificate may have been renewed
        command: /bin/sh -c 'while :; do sleep 6h & wait \$\$!; nginx -s reload; done & exec /docker-entrypoint.sh nginx -g "daemon off;"'
        environment:
            - WEB_DOMAIN=${DOMAIN}
            - PHP_ADDRESS=${PHP_ADDRESS}
        ports:
            - "${NGINX_HTTP_PORT}:80"
            - "${NGINX_HTTPS_PORT}:443"
        volumes:
            - ./docker/nginx/default.conf.template:/etc/nginx/templates/default.conf.template:ro
            - ./docker/certbot/www:/var/www/certbot:ro
            - ./docker/certbot/.files:/etc/letsencrypt:ro
            - ./public:/var/www/social/public:ro
        extra_hosts:
            - "host.docker.internal:host-gateway"
EOF

if echo "${DOCKER}" | grep -Fq '"php"'; then
    cat <<EOF
        depends_on:
            - php
EOF
fi
echo
