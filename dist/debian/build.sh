#!/bin/sh

# Build the package for Debian, in ../.. or in the folder given. Needs composer, debhelper, dpkg-dev and git

set -e

cd "$(dirname "$0")/../.."
OUTPUT=$(realpath "${1:-.}")
VERSION="3.0.0~dev$(TZ=UTC git log -1 --format=%cd --date=format-local:%Y%m%d%H%M%S).$(git rev-parse --short HEAD)"

BUILD=$(mktemp -d)
trap 'rm -rf "${BUILD}"' EXIT
mkdir "${BUILD}/gnu-social"
git archive HEAD | tar -x -C "${BUILD}/gnu-social"
cd "${BUILD}/gnu-social"
mv dist/debian/debian .
cat > debian/changelog <<EOF
gnu-social (${VERSION}) unstable; urgency=medium

  * See https://github.com/YJSoft/gnu-social/commits/v3

 -- yjsoft <yjsoft@yjsoft.xyz>  $(date -R)
EOF

dist/common/vendor.sh
dpkg-buildpackage --build=binary --no-sign
cp "${BUILD}"/gnu-social_*.deb "${OUTPUT}/"
