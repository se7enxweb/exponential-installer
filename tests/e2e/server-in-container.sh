#!/bin/sh
# The server extension (expinstaller) inside a real Exponential: quickstart in a fresh container, then the
# extension is activated there, its tables made, the signed fixture files published, and the routes exercised:
# installer.sh, manifest + signature, recipes, a report, a verification failure, the aggregation cronjob and the
# stats API. No IP may appear in the database afterwards.
#   tests/e2e/server-in-container.sh <image> [base-url]
set -eu
IMAGE=${1:-docker.io/library/debian:12}
BASE=${2:-http://127.0.0.1:8099}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
ENGINE=$(command -v podman || command -v docker)
"$ENGINE" run --rm --network host -e EXP_INSTALL_TELEMETRY=0 \
    -v "$ROOT/server/expinstaller:/src/expinstaller:ro" -v "$ROOT/build/www:/src/www:ro" -v "$ROOT/tests/e2e/server-checks.sh:/src/server-checks.sh:ro" \
    "$IMAGE" sh -c "apt-get update -qq >/dev/null && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq curl ca-certificates sqlite3 >/dev/null 2>&1; \
        cd /root && curl -fsSL $BASE/installer.sh | sh -s -- --yes --quickstart --plain >/root/install.log 2>&1; tail -3 /root/install.log; sh /src/server-checks.sh"
