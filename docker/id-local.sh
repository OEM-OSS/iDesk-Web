#!/bin/sh
set -eu
cd "$IDESK_SERVER_DIR"
set -- /usr/bin/idesk-hbbs -p "$IDESK_HBBS_PORT" -k _ --trusted-proxies="$IDESK_WS_TRUSTED_PROXIES"
if [ "$IDESK_MANAGED_POOL" = 1 ]; then
    # Two empty entries override stale .env lists before the policy arrives.
    exec "$@" --relay-servers=,
fi
# Keep the original .env > advertised environment precedence until takeover.
exec env "RELAY-SERVERS=${IDESK_RELAY_SERVER:-}" "$@"
