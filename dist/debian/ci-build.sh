#!/bin/sh

# Build the package in a new container. See .github/workflows/packages.yml

set -e

export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -qy --no-install-recommends build-essential ca-certificates composer debhelper git lintian unzip > /dev/null
git config --global --add safe.directory '*'
git clone -q /source /tmp/source
/tmp/source/dist/debian/build.sh /output
lintian --no-tag-display-limit --suppress-tags embedded-javascript-library,extra-license-file,package-contains-documentation-outside-usr-share-doc /output/*.deb | grep -v '^[IN]:' | cut -d' ' -f1-4 | sort | uniq -c | sort -rn | head -30 || true
