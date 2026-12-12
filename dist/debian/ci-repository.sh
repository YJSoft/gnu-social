#!/bin/sh

# Check that the packages of a repository can be installed, in a new container for each version of Debian
# Usage: dist/debian/ci-repository.sh folder codename...

set -e

python3 -m http.server 8099 --directory "$1" > /dev/null 2>&1 &
SERVER=$!
trap 'kill "${SERVER}"' EXIT
shift

for codename in "$@"; do
    # It's what the documentation says, except for the address
    docker run --rm --network host "debian:${codename}" sh -e -c '
        apt-get update -q && apt-get install -qy --no-install-recommends ca-certificates curl > /dev/null
        curl -fsSL --retry 5 --retry-connrefused -o /etc/apt/keyrings/gnu-social.gpg http://localhost:8099/gnu-social.gpg
        . /etc/os-release
        cat > /etc/apt/sources.list.d/gnu-social.sources <<EOF
Types: deb
URIs: http://localhost:8099
Suites: ${VERSION_CODENAME}
Components: main
Signed-By: /etc/apt/keyrings/gnu-social.gpg
EOF
        apt-get update --error-on=any
        apt-get install -qy --no-install-recommends gnu-social > /dev/null
        apt-cache policy gnu-social | grep -F "http://localhost:8099 ${VERSION_CODENAME}/main"
        gnu-social-setup --help > /dev/null'
done
