#!/bin/sh

# The keys that sign the tokens of the applications
cd "$(dirname "$0")/../../.." || exit 1

mkdir -p file/oauth && cd file/oauth || exit 1

if [ ! -f private.key ]; then
    (umask 077 && openssl genrsa -out private.key 4096) || exit 1
    openssl rsa -in private.key -pubout -out public.key || exit 1
    chmod 600 private.key public.key

    # In docker this is run by root, rather than by the user of PHP
    if [ "$(id -u)" -eq 0 ]; then
        chown www-data:www-data private.key public.key
    fi
else
    echo "Keys exist, nothing to do"
fi
