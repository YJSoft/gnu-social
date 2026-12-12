#!/bin/sh

# Install the package that was built, as an user would do. See .github/workflows/packages.yml

set -e

export DEBIAN_FRONTEND=noninteractive
# The suggested ones aren't installed, and the recommended ones are. Without this it wouldn't be upgraded to the same version
apt-get install -qy --reinstall /output/*.deb
dpkg -l | grep -E 'php|vips|postgresql|nginx' | awk '{print $2, $3}'
