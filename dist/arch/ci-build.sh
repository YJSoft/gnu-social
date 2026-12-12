#!/bin/sh

# Build the package in a new container. See .github/workflows/packages.yml

set -e

pacman -Syu --noconfirm --needed base-devel composer git > /dev/null
useradd --create-home builder # makepkg refuses to run as root
echo 'builder ALL=(ALL) NOPASSWD: ALL' > /etc/sudoers.d/builder
cp -r /source/dist/arch /tmp/arch
chown -R builder /tmp/arch
git config --system --add safe.directory '*'
COMMIT=$(git -C /source rev-parse HEAD)
cd /tmp/arch
runuser -u builder -- env "GNU_SOCIAL_SOURCE=file:///source#commit=${COMMIT}" makepkg --syncdeps --noconfirm
cp ./*.pkg.tar.* /output/
