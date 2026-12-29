#!/bin/sh
# Builds the Locaweb package of the webhook receiver (docs/technical/webhook-deploy-locaweb.md):
#   sh scripts/package-webhook-receiver.sh /tmp/webhook-receiver.tar.gz
set -eu
out=${1:?usage: package-webhook-receiver.sh <file.tar.gz>}
root=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/webhook-receiver" "$tmp/public_html"
cp -R "$root/webhook-receiver/src" "$root/webhook-receiver/bin" "$root/webhook-receiver/public" "$tmp/webhook-receiver/"
cp "$root/webhook-receiver/config.example.php" "$tmp/config.example.php"
printf "<?php\n\nrequire __DIR__ . '/../webhook-receiver/public/index.php';\n" > "$tmp/public_html/index.php"
cp "$root/webhook-receiver/public/.htaccess" "$tmp/public_html/.htaccess"
tar -czf "$out" -C "$tmp" .
