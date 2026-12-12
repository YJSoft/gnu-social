#!/bin/sh

# Run something in the container for development, see docker/tooling
tooling_exec () {
    if docker compose version > /dev/null 2>&1; then
        docker compose -f docker/tooling/docker-compose.yaml exec php "$@"
    else
        docker-compose -f docker/tooling/docker-compose.yaml exec php "$@"
    fi
}
