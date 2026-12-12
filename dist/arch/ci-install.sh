#!/bin/sh

# Install the package that was built, as an user would do. See .github/workflows/packages.yml

set -e

if [ ! -x /usr/bin/nginx ]; then pacman -Syu --noconfirm postgresql nginx; fi
pacman -U --noconfirm /output/*.pkg.tar.*
pacman -Q | grep -E 'php|vips|postgresql|nginx'
