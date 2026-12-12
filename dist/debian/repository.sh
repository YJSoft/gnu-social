#!/bin/sh

# Make a repository for apt, signed with the key that gpg has. It only has the packages given, which can be for several
# versions of Debian. Needs apt-utils and gpg
# Usage: dist/debian/repository.sh output codename=folder-with-packages...

set -e

# The package is for any of them
ARCHITECTURES='amd64 arm64 armhf i386 ppc64el riscv64 s390x'

mkdir -p "$1"
OUTPUT=$(realpath "$1")
shift

for suite in "$@"; do
    CODENAME="${suite%%=*}"
    mkdir -p "${OUTPUT}/pool/${CODENAME}"
    cp "${suite#*=}"/*.deb "${OUTPUT}/pool/${CODENAME}/"
    cd "${OUTPUT}"

    apt-ftparchive packages "pool/${CODENAME}" > packages
    [ -s packages ]
    for arch in ${ARCHITECTURES}; do
        mkdir -p "dists/${CODENAME}/main/binary-${arch}"
        cp packages "dists/${CODENAME}/main/binary-${arch}/Packages"
        gzip -9n -k "dists/${CODENAME}/main/binary-${arch}/Packages"
    done
    rm packages

    apt-ftparchive \
        -o "APT::FTPArchive::Release::Origin=GNU social" \
        -o "APT::FTPArchive::Release::Label=GNU social" \
        -o "APT::FTPArchive::Release::Suite=${CODENAME}" \
        -o "APT::FTPArchive::Release::Codename=${CODENAME}" \
        -o "APT::FTPArchive::Release::Architectures=${ARCHITECTURES}" \
        -o "APT::FTPArchive::Release::Components=main" \
        release "dists/${CODENAME}" > Release
    mv Release "dists/${CODENAME}/Release"
    gpg --batch --yes --clearsign -o "dists/${CODENAME}/InRelease" "dists/${CODENAME}/Release"
    gpg --batch --yes --armor --detach-sign -o "dists/${CODENAME}/Release.gpg" "dists/${CODENAME}/Release"
    cd - > /dev/null
done

# What apt needs to check the signatures
gpg --batch --yes --export -o "${OUTPUT}/gnu-social.gpg"
