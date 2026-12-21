#!/bin/sh
# Exercise only the selection and preflight helpers against disposable fixtures.
set -eu
. ./docker/installation.sh
root=$(mktemp -d)
trap 'rm -rf "$root"' EXIT
EMBEDDED=1

reject() {
    if ( "$@" ) 2>/dev/null; then
        echo "Expected refusal in $1 ($case_name)" >&2
        exit 1
    fi
}

(
    export CORTENDESK_HTTP_PORT=8088 CORTENDESK_EMBEDDED_SERVER=false
    export CORTENDESK_ID_SERVER=old IDESK_ID_SERVER=new RUSTDESK_WS_HOST=bridge
    idesk_import_settings
    [ "$IDESK_HTTP_PORT" = 8088 ] && [ "$IDESK_EMBEDDED_SERVER" = false ] || exit 1
    [ "$IDESK_ID_SERVER" = new ] && [ "$IDESK_WS_HOST" = bridge ] || exit 1
    export CORTENDESK_SERVER_SECRET=first IDESK_SERVER_SECRET=second
    case_name=conflicting-aliases
    reject idesk_import_settings
)
(
    idesk_select_storage "$root"
    [ "$DB_DATABASE" = "$root/idesk.sqlite" ] && [ "$RD_DIR" = "$root/idesk-server" ] || exit 1
    [ ! -e "$DB_DATABASE" ] && [ ! -e "$RD_DIR" ] || exit 1
)
(
    IDESK_INSTALL_MODE=upgrade
    case_name=empty-upgrade
    reject idesk_select_storage "$root"
)
printf db > "$root/cortendesk.sqlite"
case_name=missing-app-key
reject idesk_select_storage "$root"
printf original > "$root/.app_key"
case_name=missing-secret
reject idesk_select_storage "$root"
printf link > "$root/.server_secret"
mkdir "$root/rustdesk"
case_name=missing-key
reject idesk_select_storage "$root"
# Synthetic byte-count fixture only. No keypair is generated or used.
head -c 64 /dev/zero | base64 | tr -d '\n' > "$root/rustdesk/id_ed25519"
(
    IDESK_INSTALL_MODE=upgrade
    case_name=missing-peer-db
    reject idesk_select_storage "$root"
)
printf peers > "$root/rustdesk/db_v2.sqlite3"
(
    IDESK_INSTALL_MODE=upgrade
    export CORTENDESK_RUSTDESK_DIR="$root/rustdesk"
    idesk_import_settings
    idesk_select_storage "$root"
    [ "$DB_DATABASE" = "$root/cortendesk.sqlite" ] && [ "$RD_DIR" = "$root/rustdesk" ] || exit 1
    [ "$(cat "$DB_DATABASE")" = db ] && [ "$(cat "$RD_DIR/db_v2.sqlite3")" = peers ] || exit 1
)
(
    APP_KEY=other
    case_name=wrong-app-key
    reject idesk_select_storage "$root"
)
(
    IDESK_PUBLIC_KEY=other
    case_name=wrong-public-key
    reject idesk_select_storage "$root"
)
(
    IDESK_PRIVATE_KEY_FILE="$root/.app_key"
    case_name=conflicting-mounted-key
    reject idesk_select_storage "$root"
)
(
    DB_CONNECTION=mysql DB_DATABASE=previous
    idesk_select_storage "$root"
    [ "$DB_DATABASE" = previous ]
)
printf other > "$root/idesk.sqlite"
case_name=two-databases
reject idesk_select_storage "$root"
DB_DATABASE="$root/cortendesk.sqlite"
mkdir "$root/idesk-server"
case_name=two-identities
reject idesk_select_storage "$root"
EMBEDDED=0
idesk_select_storage "$root"
[ "$DB_DATABASE" = "$root/cortendesk.sqlite" ]
