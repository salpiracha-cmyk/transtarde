#!/bin/sh
set -eu
app_dir=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
private_dir=$(dirname -- "$app_dir")/transtrade_private

# Check for restore maintenance and pending work without starting PHP.
[ ! -f "$private_dir/restore-maintenance.lock" ] || exit 0
if [ -f "$private_dir/pohanch-retry-initialized" ] && [ ! -f "$private_dir/pohanch-retry-pending.json" ]; then
    exit 0
fi
exec /usr/bin/php "$app_dir/scripts/reconcile-pohanch-receipts.php"
