#!/bin/sh

# The queue, and what shows what's new without reloading
sh docker/php/docker-compose.fragment.sh worker
sh docker/php/docker-compose.fragment.sh streaming
