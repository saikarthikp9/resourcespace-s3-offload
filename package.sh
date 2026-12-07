#!/usr/bin/env sh
set -eu

cd "$(dirname "$0")"
version=$(sed -n 's/^version: //p' s3_offload/s3_offload.yaml)
if [ "$(grep -c '^version: ' s3_offload/s3_offload.yaml || true)" -ne 1 ] || ! printf '%s\n' "$version" | grep -Eq '^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$'; then
    echo 'Expected exactly one semantic version in s3_offload/s3_offload.yaml.' >&2
    exit 1
fi
composer install --working-dir=s3_offload --no-dev --prefer-dist --classmap-authoritative
php tests/archive.php
php tests/paths.php

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT HUP INT TERM
mkdir -p "$stage/s3_offload" "$stage/s3_offload_runtime" dist
for component in s3_offload.yaml dbstruct hooks include pages tools; do
    cp -R "s3_offload/$component" "$stage/s3_offload/"
done
cp -R s3_offload/vendor "$stage/s3_offload_runtime/"
cp s3_offload/composer.json s3_offload/composer.lock "$stage/s3_offload_runtime/"
cp README.md LICENSE "$stage/"
COPYFILE_DISABLE=1 tar --no-xattrs -C "$stage" -czf "dist/s3-offload-$version.tar.gz" README.md LICENSE s3_offload s3_offload_runtime
