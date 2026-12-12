#!/bin/sh

# The services that use PHP, which are the same except for the command

has_service () {
    echo "${DOCKER}" | grep -Fq "\"$1\""
}

NAME="${1:-php}"

cat <<EOF
    ${NAME}:
        build: ./docker/php
        image: gnu-social-php
        command: ${NAME}
        restart: always
        volumes:
            - .:/var/www/social
            - /var/www/social/docker # Has passwords, and isn't needed
        extra_hosts:
            - "host.docker.internal:host-gateway" # Services that run outside of docker
EOF

if [ "${NAME}" = 'php' ]; then
    cat <<EOF
        env_file:
            - ./docker/social/social.env
        healthcheck:
            test: nc -z 127.0.0.1 9000
            interval: 10s
            start_period: 15m # It may have to download and install
EOF
    if ! has_service nginx; then
        cat <<EOF
        ports:
            - "127.0.0.1:${PHP_PORT}:9000"
EOF
    fi
fi

if has_service db || has_service redis; then
    echo '        depends_on:'
    if has_service db; then
        cat <<EOF
            db:
                condition: service_healthy
EOF
    fi
    if has_service redis; then
        cat <<EOF
            redis:
                condition: service_started
EOF
    fi
fi
echo
