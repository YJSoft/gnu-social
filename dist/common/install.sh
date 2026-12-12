#!/bin/sh

# Put everything in its place, for the packages of distributions. The dependencies have to be in `vendor` already
# Usage: dist/common/install.sh destination group-of-the-web-server

set -e

DEST="$1"
WEB_GROUP="$2"
cd "$(dirname "$0")/../.."

# The code, that nobody can change
CODE="${DEST}/usr/share/gnu-social"
mkdir -p "${CODE}/bin"
cp -R components composer.json config extlib migrations plugins public social.yaml src templates translations vendor "${CODE}/"
cp bin/console bin/install_plugins.sh "${CODE}/bin/"
sed 's/^APP_ENV=.*/APP_ENV=prod/' .env > "${CODE}/.env"
# Only of use for who changes it
find "${CODE}" -name .git -prune -exec rm -rf {} +
find "${CODE}/components" "${CODE}/plugins" -type d \( -name tests -o -name Test \) -prune -exec rm -rf {} +
find "${CODE}" -name '.git*' -type f -delete
find "${CODE}" -type f ! -path '*/bin/*' -exec chmod a-x {} +
chmod -R u=rwX,go=rX "${CODE}"

# The configuration and what changes are elsewhere
ln -s /etc/gnu-social/env "${CODE}/.env.local"
ln -s /etc/gnu-social/social.local.yaml "${CODE}/social.local.yaml"
ln -s /var/lib/gnu-social/var "${CODE}/var"
ln -s /var/lib/gnu-social/file "${CODE}/file"

install -Dm755 dist/common/gnu-social "${DEST}/usr/bin/gnu-social"
install -Dm755 dist/common/gnu-social-setup "${DEST}/usr/bin/gnu-social-setup"
install -Dm755 dist/common/php-fpm "${DEST}/usr/lib/gnu-social/php-fpm"
install -Dm644 dist/common/php.ini "${DEST}/etc/gnu-social/php.d/gnu-social.ini"
install -d "${DEST}/usr/share/doc/gnu-social"
sed "s/@WEB_GROUP@/${WEB_GROUP}/" dist/common/php-fpm.conf > "${DEST}/etc/gnu-social/php-fpm.conf"
chmod 644 "${DEST}/etc/gnu-social/php-fpm.conf"
install -Dm644 dist/common/nginx.conf "${DEST}/usr/share/gnu-social/dist/nginx.conf"
install -Dm644 dist/common/README.md "${DEST}/usr/share/doc/gnu-social/README.md"
for unit in dist/common/systemd/*.service; do
    install -Dm644 "${unit}" "${DEST}/usr/lib/systemd/system/$(basename "${unit}")"
done
install -Dm644 dist/common/systemd/sysusers.conf "${DEST}/usr/lib/sysusers.d/gnu-social.conf"
install -Dm644 dist/common/systemd/tmpfiles.conf "${DEST}/usr/lib/tmpfiles.d/gnu-social.conf"
