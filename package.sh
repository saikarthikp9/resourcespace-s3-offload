#!/usr/bin/env sh
set -eu

cd "$(dirname "$0")"
composer install --working-dir=s3_offload --no-dev --prefer-dist --classmap-authoritative
php tests/archive.php

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT HUP INT TERM
mkdir -p "$stage/s3_offload" "$stage/s3_offload_runtime" dist
for component in s3_offload.yaml dbstruct hooks include pages tools; do
    cp -R "s3_offload/$component" "$stage/s3_offload/"
done
cp -R s3_offload/vendor "$stage/s3_offload_runtime/"
cp README.md LICENSE "$stage/"
COPYFILE_DISABLE=1 tar --no-xattrs -C "$stage" -czf dist/s3-offload-1.0.0.tar.gz README.md LICENSE s3_offload s3_offload_runtime
