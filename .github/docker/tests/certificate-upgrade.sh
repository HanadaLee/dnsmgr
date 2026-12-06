#!/bin/sh
set -eu
old=$1
candidate=$2
fixture=$(cd "$(dirname "$0")" && pwd)/certificate-upgrade.php
state=$(mktemp -d)
cleanup() { rm -f "$state/orders.sqlite" "$state/checksum" "$state"/*.lock; rmdir "$state"; }
trap cleanup EXIT
run() { docker run --rm --network none --mount "type=bind,src=$state,dst=/state" --mount "type=bind,src=$fixture,dst=/tmp/cert-test.php,readonly" --entrypoint php "$1" /tmp/cert-test.php "$2"; }
run "$old" seed
run "$candidate" verify
run "$candidate" verify
