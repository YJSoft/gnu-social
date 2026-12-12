#!/bin/sh

cat <<EOF
    db:
        image: postgres:17-alpine
        restart: always
        shm_size: 128mb
        environment:
            - PGDATA=/var/lib/postgres/data
        env_file:
            - ./docker/db/db.env
        volumes:
            - database:/var/lib/postgres/data
        healthcheck:
            # With an address, since while it's being created it only listens in the socket
            test: pg_isready -q -h 127.0.0.1 -U postgres
            interval: 5s
            retries: 60
EOF

# Only needed by services that aren't containers, so don't offer it to the network
if ! echo "${DOCKER}" | grep -Fq '"php"' || ! echo "${DOCKER}" | grep -Fq '"worker"'; then
    cat <<EOF
        ports:
            - "127.0.0.1:5432:5432"
EOF
fi
echo
