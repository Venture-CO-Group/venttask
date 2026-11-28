#!/bin/sh
set -e

# ADR-0009/0010: production runs only the checksum-verified crypto-core release, never a local source build (arm64).
if [ "$APP_ENV" = "production" ] && [ "$(cat /opt/crypto-core/SOURCE 2>/dev/null)" != "release" ]; then
    echo "crypto-core: production needs the verified release library (amd64 image)." >&2
    exit 1
fi

exec "$@"
