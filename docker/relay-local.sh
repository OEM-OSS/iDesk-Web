#!/bin/sh
# The local relay only receives its own configuration. Never import the
# console's database, identity, private key or server link credentials.
set -eu
cd /data/relay-local
umask 077
case "${1:-}" in
    check) set -- /usr/bin/idesk-utils check-config hbbr ;;
    '') set -- /usr/bin/idesk-hbbr -p "$IDESK_HBBR_PORT" --trusted-proxies="$IDESK_WS_TRUSTED_PROXIES" ;;
    *) exit 1 ;;
esac
exec env -i PATH=/usr/local/bin:/usr/bin:/bin RUST_LOG="${RUST_LOG:-info}" \
    IDESK_RELAY_REJECT_ANONYMOUS="${IDESK_RELAY_REJECT_ANONYMOUS:-false}" \
    IDESK_RELAY_TICKET_MODE="${IDESK_RELAY_TICKET_MODE:-}" \
    IDESK_NODE_URL="http://127.0.0.1:$IDESK_HTTP_PORT" \
    IDESK_NODE_UID="$IDESK_LOCAL_RELAY_UID" \
    IDESK_NODE_DATA_DIR=/data/relay-local \
    IDESK_NODE_TOKEN_FILE=/data/relay-local/node_token \
    "$@"
