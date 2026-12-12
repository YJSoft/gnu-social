#!/bin/sh

# It's only a cache, so it doesn't have to be kept
cat <<EOF
    redis:
        image: redis:8-alpine
        restart: always
        command: redis-server --save "" --appendonly no --maxmemory 256mb --maxmemory-policy allkeys-lru
EOF

# Only needed by services that aren't containers, so don't offer it to the network
if ! echo "${DOCKER}" | grep -Fq '"php"' || ! echo "${DOCKER}" | grep -Fq '"worker"'; then
    cat <<EOF
        ports:
            - "127.0.0.1:6379:6379"
EOF
fi
echo
