#!/bin/sh

# Download the dependencies that go in the packages

# The modules of PHP are dependencies of the packages, so they aren't needed now. One of the plugins of composer is to
# merge the dependencies of our own plugins, but they already are in composer.lock
cd "$(dirname "$0")/../.." && \
    COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-scripts --no-plugins --no-interaction --no-progress \
                             --optimize-autoloader --ignore-platform-req='ext-*'
