#!/bin/sh

# What the containers that use PHP do: install or upgrade GNU social and answer requests, or wait for that and then
# handle the queue or the streaming

cd /var/www/social || exit 1

console () {
    su-exec www-data php bin/console --no-interaction "$@"
}

install_social () {
    if [ "${APP_ENV:-prod}" = 'prod' ]; then NO_DEV='--no-dev'; else NO_DEV=''; fi
    # shellcheck disable=SC2086
    composer install --no-interaction --no-progress --optimize-autoloader ${NO_DEV} || return 1

    # All of the folder belongs to who installed it, and PHP only has to write in these
    mkdir -p var file
    chown -R www-data:www-data var file
    for config in .env.local social.local.yaml; do
        if [ -f "${config}" ]; then chgrp www-data "${config}" && chmod ug+rw,o-rwx "${config}" || return 1; fi
    done

    console cache:clear || return 1
    if [ -n "${SOCIAL_ADMIN_NICK}" ]; then
        echo "${SOCIAL_ADMIN_PASSWORD}" | console app:install --wait=300 --operator="${SOCIAL_ADMIN_NICK}" --email="${SOCIAL_ADMIN_EMAIL}"
    else
        console app:install --wait=300
    fi
}

wait_for_social () {
    until console app:install --check > /dev/null 2>&1; do
        echo 'Waiting for GNU social to be installed...'
        sleep 5
    done
}

case "${1:-php}" in
    'php')
        install_social || exit 1
        exec php-fpm85 --nodaemonize
        ;;
    'install')
        install_social
        ;;
    'worker')
        wait_for_social
        # It exits from time to time, and docker starts it again
        exec su-exec www-data php bin/console messenger:consume high low --limit=200 --memory-limit=256M --time-limit=3600
        ;;
    'streaming')
        wait_for_social
        exec su-exec www-data php bin/console streaming:serve
        ;;
    'tooling')
        composer install --no-interaction --no-progress && bin/install_plugins.sh || exit 1
        exec sleep infinity
        ;;
    *)
        exec "$@"
        ;;
esac
