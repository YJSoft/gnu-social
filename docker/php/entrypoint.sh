#!/bin/sh

# What the containers that use PHP do: install or upgrade GNU social and answer requests, or wait for that and then
# handle the queue or the streaming. With the published image, also the web server
#
# `social console ...` runs a command of bin/console

cd /var/www/social || exit 1

console () {
    su-exec www-data php bin/console --no-interaction "$@"
}

yaml_quote () {
    printf "'%s'" "$(printf '%s' "$1" | sed "s/'/''/g")"
}

# The published image has the code, and all that changes is in a volume
prepare_data () {
    mkdir -p "${SOCIAL_DATA}/var" "${SOCIAL_DATA}/file"
    if [ ! -f "${SOCIAL_DATA}/env" ]; then
        (umask 077 && echo "APP_SECRET=$(openssl rand -hex 32)" > "${SOCIAL_DATA}/env") || return 1
    fi
    if [ ! -f "${SOCIAL_DATA}/social.local.yaml" ]; then
        if [ -z "${SOCIAL_DOMAIN}" ]; then
            echo 'Set SOCIAL_DOMAIN to the address of the node' >&2
            return 1
        fi
        # Only the first time, as the settings can be changed in the site
        (
            umask 077
            cat > "${SOCIAL_DATA}/social.local.yaml" <<EOF
parameters:
  locals:
    gnusocial:
      site:
        server: $(yaml_quote "${SOCIAL_DOMAIN}")
        name: $(yaml_quote "${SOCIAL_NAME:-${SOCIAL_DOMAIN}}")
      cache:
        adapters:
          default: $(yaml_quote "${SOCIAL_CACHE:-filesystem}")
    streaming:
      address: 0.0.0.0:4040 # Only other containers can connect to it
EOF
        ) || return 1
    fi
    chown -R www-data:www-data "${SOCIAL_DATA}"
}

prepare_code () {
    if [ "${APP_ENV:-prod}" = 'prod' ]; then NO_DEV='--no-dev'; else NO_DEV=''; fi
    # shellcheck disable=SC2086
    composer install --no-interaction --no-progress --optimize-autoloader ${NO_DEV} || return 1

    # All of the folder belongs to who installed it, and PHP only has to write in these
    mkdir -p var file
    chown -R www-data:www-data var file
    for config in .env.local social.local.yaml; do
        if [ -f "${config}" ]; then chgrp www-data "${config}" && chmod ug+rw,o-rwx "${config}" || return 1; fi
    done
}

install_social () {
    if [ -n "${SOCIAL_DATA}" ]; then prepare_data || return 1; else prepare_code || return 1; fi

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
    'web')
        exec nginx
        ;;
    'console')
        shift
        exec su-exec www-data php bin/console "$@"
        ;;
    'tooling')
        composer install --no-interaction --no-progress && bin/install_plugins.sh || exit 1
        exec sleep infinity
        ;;
    *)
        exec "$@"
        ;;
esac
