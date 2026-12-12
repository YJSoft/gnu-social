#!/bin/sh

# Let's Encrypt recommends to check whether the certificate has to be renewed twice a day
cat <<EOF
    certbot:
        image: certbot/certbot
        restart: always
        entrypoint: /bin/sh -c 'trap exit TERM; while :; do certbot renew --quiet; sleep 12h & wait \$\$!; done'
        volumes:
            - ./docker/certbot/www:/var/www/certbot
            - ./docker/certbot/.files:/etc/letsencrypt

EOF
