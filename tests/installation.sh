#!/bin/sh
# Exercise only the selection and preflight helpers against disposable fixtures.
set -eu
. ./docker/installation.sh
root=$(mktemp -d)
trap 'rm -rf "$root"' EXIT
EMBEDDED=1

# No PHP installation in this job. The real SQLite probe runs in Pest and
# against the stopped container volume before an image can be published.
idesk_peer_state() {
    case "$(cat "$1")" in
        peers) echo ready ;;
        header) echo empty ;;
        *) echo invalid ;;
    esac
}

# Every peer-restore probe stays local to these fixtures. Only the explicit
# committed-batch case may pass without a live peer database.
php() {
    [ "$1" = artisan ] && [ "$2" = idesk:apply-server-restore ] && [ "$3" = --check-peer-restore ] &&
        [ "${committed_restore:-0}" = 1 ]
}

reject() {
    if ( "$@" ) 2>/dev/null; then
        echo "Expected refusal in $1 ($case_name)" >&2
        exit 1
    fi
}

(
    export CORTENDESK_HTTP_PORT=8088 CORTENDESK_EMBEDDED_SERVER=false
    export CORTENDESK_ID_SERVER=old IDESK_ID_SERVER=new RUSTDESK_WS_HOST=bridge
    export CORTENDESK_HBBS_PORT=22116 CORTENDESK_HBBR_PORT=22117 IDESK_HBBR_PORT=22317
    idesk_import_settings
    idesk_configure_roles
    idesk_configure_ports
    idesk_configure_bridge
    [ "$IDESK_HTTP_PORT" = 8088 ] && [ "$IDESK_EMBEDDED_SERVER" = false ] || exit 1
    [ "$IDESK_ID_SERVER" = new ] && [ "$IDESK_WS_HOST" = bridge ] || exit 1
    [ "$IDESK_HBBS_WS_PORT" = 22118 ] && [ "$IDESK_HBBR_WS_PORT" = 22319 ] || exit 1
    [ "$EMBEDDED:$RELAY_EMBEDDED" = 0:0 ]
    [ "$IDESK_RELAY_WS_ROUTE" = 'proxy_pass http://$rd_ws_host:22319/;' ]
    export CORTENDESK_SERVER_SECRET=first IDESK_SERVER_SECRET=second
    case_name=conflicting-aliases
    reject idesk_import_settings
)
(
    unset IDESK_EMBEDDED_SERVER IDESK_EMBEDDED_HBBS IDESK_EMBEDDED_HBBR
    idesk_configure_roles
    [ "$EMBEDDED:$RELAY_EMBEDDED" = 1:1 ]
    export IDESK_EMBEDDED_SERVER=off IDESK_EMBEDDED_HBBS=On IDESK_EMBEDDED_HBBR=
    idesk_configure_roles
    [ "$EMBEDDED:$RELAY_EMBEDDED" = 1:0 ]
    [ "$IDESK_EMBEDDED_HBBS:$IDESK_EMBEDDED_HBBR" = true:false ]
    IDESK_HTTP_PORT=21117 IDESK_WS_HOST=other
    idesk_configure_ports
    idesk_configure_bridge
    [ "$IDESK_WS_HOST" = 127.0.0.1 ]
    [ "$IDESK_RELAY_WS_ROUTE" = 'return 503;' ]
    case_name=occupied-id-port
    IDESK_HTTP_PORT=21116 reject idesk_configure_ports
    IDESK_EMBEDDED_HBBR=yes
    idesk_configure_roles
    [ "$EMBEDDED:$RELAY_EMBEDDED" = 1:1 ]
    case_name=unsupported-relay-only
    IDESK_EMBEDDED_HBBS=false reject idesk_configure_roles
    case_name=malformed-flag
    IDESK_EMBEDDED_HBBR=maybe reject idesk_configure_roles
)
(
    export IDESK_EMBEDDED_SERVER=true IDESK_EMBEDDED_HBBS=0 IDESK_EMBEDDED_HBBR=no
    idesk_configure_roles
    IDESK_HTTP_PORT=21116 IDESK_ID_SERVER='[2001:db8::1]:22116'
    idesk_configure_ports
    idesk_configure_bridge
    [ "$IDESK_WS_HOST" = '[2001:db8::1]' ]
    [ "$IDESK_RELAY_WS_ROUTE" = 'proxy_pass http://$rd_ws_host:21119/;' ]
    case_name=invalid-external-ws-host
    IDESK_WS_HOST='external:21119' reject idesk_configure_bridge
    IDESK_WS_HOST='external";' reject idesk_configure_bridge
    case_name=occupied-fpm-port
    IDESK_HTTP_PORT=9000 reject idesk_configure_ports
)
(
    unset IDESK_HBBS_PORT IDESK_HBBR_PORT IDESK_HTTP_PORT
    idesk_configure_ports
    [ "$IDESK_HTTP_PORT" = 8080 ]
    [ "$IDESK_HBBS_PORT" = 21116 ] && [ "$IDESK_HBBS_WS_PORT" = 21118 ] || exit 1
    [ "$IDESK_HBBR_PORT" = 21117 ] && [ "$IDESK_HBBR_WS_PORT" = 21119 ] || exit 1

    case_name=invalid-id-port
    for p in 0 1 2 65534 65535 999999999999999999999 08080 -1 text; do
        IDESK_HBBS_PORT="$p" reject idesk_configure_ports
    done
    case_name=invalid-relay-port
    for p in 0 65534 65535 010 -1 text; do
        IDESK_HBBR_PORT="$p" reject idesk_configure_ports
    done
    case_name=console-conflict
    for p in 9000 21115 21116 21117 21118 21119; do
        IDESK_HTTP_PORT="$p" reject idesk_configure_ports
    done
    case_name=listener-conflict
    for p in 21113 21114 21115 21116 21118 8998 9000; do
        IDESK_HBBR_PORT="$p" reject idesk_configure_ports
    done
    IDESK_HBBS_PORT=9001 reject idesk_configure_ports
    # Moving the listeners releases their original ports for the console.
    IDESK_HTTP_PORT=21116 IDESK_HBBS_PORT=65532 IDESK_HBBR_PORT=65533
    idesk_configure_ports
    [ "$IDESK_HBBS_WS_PORT" = 65534 ] && [ "$IDESK_HBBR_WS_PORT" = 65535 ] || exit 1
)
(
    export CORTENDESK_INSTALL_MODE=upgrade
    idesk_import_settings
    [ "$IDESK_INSTALL_MODE" = upgrade ] || exit 1
    export IDESK_INSTALL_MODE=auto
    case_name=conflicting-install-mode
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
(
    # Inspect before generating a key, including when only DB_URL sets the driver.
    php() {
        [ "$1" = artisan ] && [ "$2" = idesk:inspect-console-database ] && [ "$3" = --with-target ] || exit 1
        printf '%s:%s\n' "$database_state" "$database_target"
    }
    DB_CONNECTION=mysql DB_DATABASE=previous
    database_target=$(printf '%064d' 1)
    database_state=foreign
    case_name=non-console-schema
    reject idesk_check_database
    database_state=partial
    idesk_check_database
    case_name=partial-without-matching-initialization
    APP_KEY=original EMBEDDED=0 reject idesk_select_storage "$root"
    database_state=existing
    idesk_check_database
    case_name=existing-external-database-empty-volume
    reject idesk_select_storage "$root"
    APP_KEY=original IDESK_SERVER_SECRET=link
    case_name=existing-external-database-missing-server
    reject idesk_select_storage "$root"
    EMBEDDED=0
    idesk_select_storage "$root"
    unset APP_KEY IDESK_SERVER_SECRET
    DB_CONNECTION=sqlite DB_URL=mysql://db/previous
    idesk_check_database
    case_name=existing-via-url
    reject idesk_select_storage "$root"
    database_state=empty
    EMBEDDED=1
    idesk_check_database
    fresh="$root/external"
    mkdir "$fresh"
    idesk_select_storage "$fresh"
    [ "$DB_DATABASE" = previous ] && [ "$_resume" = 0 ] && [ ! -e "$fresh/.idesk-initializing" ] || exit 1
    idesk_begin_install "$fresh"
    [ "$(cat "$fresh/.idesk-initializing")" = "external:1:$database_target" ]
    mkdir "$RD_DIR"
    head -c 64 /dev/zero | base64 | tr -d '\n' > "$RD_DIR/id_ed25519"
    idesk_write_private "$fresh/.server_secret" link
    idesk_select_storage "$fresh"
    idesk_write_private "$fresh/.app_key" original
    idesk_select_storage "$fresh"
    [ "$_resume" = 0 ] && [ -z "$_new_install" ] || exit 1
    case_name=interrupted-external-upgrade
    IDESK_INSTALL_MODE=upgrade reject idesk_select_storage "$fresh"
    case_name=interrupted-changed-embedded
    EMBEDDED=0 reject idesk_select_storage "$fresh"
    database_target=$(printf '%064d' 2)
    idesk_check_database
    case_name=interrupted-different-external-database
    reject idesk_select_storage "$fresh"
    database_target=$(printf '%064d' 1)
    database_state=partial
    idesk_check_database
    idesk_select_storage "$fresh"
    [ "$_initial_peers" = 1 ]
    case_name=partial-upgrade
    IDESK_INSTALL_MODE=upgrade reject idesk_select_storage "$fresh"
    database_state=existing
    idesk_check_database
    idesk_select_storage "$fresh"
    [ "$_resume" = 1 ]
    touch "$fresh/.idesk-installed"
    case_name=missing-peers-with-stale-marker
    reject idesk_select_storage "$fresh"
    database_state=partial
    idesk_check_database
    case_name=completed-with-partial-external-database
    reject idesk_select_storage "$fresh"
    database_state=empty
    idesk_check_database
    case_name=completed-with-stale-initializing-marker
    reject idesk_select_storage "$fresh"
    rm "$fresh/.idesk-initializing"
    case_name=completed-with-empty-external-database
    reject idesk_select_storage "$fresh"
    EMBEDDED=0 reject idesk_select_storage "$fresh"
    printf peers > "$RD_DIR/db_v2.sqlite3"
    database_state=existing
    idesk_check_database
    idesk_select_storage "$fresh"
    IDESK_INSTALL_MODE=upgrade idesk_select_storage "$fresh"
    [ "$(cat "$fresh/.app_key")" = original ] && [ "$(cat "$RD_DIR/db_v2.sqlite3")" = peers ] || exit 1
    # An upgraded installation stays bound to its database across a change
    # of hostname or credentials. A different valid console must not pass.
    _console_id=$(printf '%064d' 5)
    idesk_finish_install
    case_name=installed-with-another-unbound-console
    idesk_check_database
    reject idesk_select_storage "$fresh"
    database_target="$(printf '%064d' 2):$(printf '%064d' 4)"
    idesk_check_database
    case_name=installed-with-different-console
    reject idesk_select_storage "$fresh"
    database_target="$(printf '%064d' 2):$(printf '%064d' 5)"
    idesk_check_database
    idesk_select_storage "$fresh"
    IDESK_INSTALL_MODE=upgrade idesk_select_storage "$fresh"
    (
        printf stale > "$fresh/idesk.sqlite"
        unset DB_CONNECTION DB_DATABASE DB_URL
        idesk_check_database
        case_name=external-configuration-missing-with-old-sqlite
        reject idesk_select_storage "$fresh"
        EMBEDDED=0 IDESK_INSTALL_MODE=upgrade DB_DATABASE="$fresh/idesk.sqlite" reject idesk_select_storage "$fresh"
        [ "$(cat "$fresh/idesk.sqlite")" = stale ] && [ "$(cat "$fresh/.idesk-installed")" = "external:$(printf '%064d' 5)" ] || exit 1
        rm "$fresh/idesk.sqlite"
    )
    database_target=$(printf '%064d' 1)
    rm "$fresh/.idesk-installed"
    database_state=empty
    idesk_check_database
    case_name=legacy-console-with-empty-external-database
    reject idesk_select_storage "$fresh"
    # A standalone server directory alone is an explicitly supported first install.
    mkdir "$root/adopt"
    cp -R "$RD_DIR" "$root/adopt/rustdesk"
    idesk_select_storage "$root/adopt"
    [ "$RD_DIR" = "$root/adopt/rustdesk" ] && [ "$_resume" = 0 ] || exit 1
    database_state=unknown
    case_name=unexpected-database-state
    reject idesk_check_database
)
(
    fresh="$root/fresh"
    mkdir "$fresh"
    idesk_select_storage "$fresh"
    idesk_begin_install "$fresh"
    [ -s "$fresh/.idesk-initializing" ]
    idesk_write_private "$fresh/.server_secret" link
    idesk_select_storage "$fresh"
    idesk_write_private "$fresh/.app_key" original
    touch "$DB_DATABASE"
    idesk_select_storage "$fresh"
    [ "$(cat "$fresh/.app_key")" = original ]
    case_name=interrupted-wrong-path
    DB_DATABASE="$fresh/different.sqlite" reject idesk_select_storage "$fresh"
    case_name=interrupted-upgrade
    IDESK_INSTALL_MODE=upgrade reject idesk_select_storage "$fresh"
    touch "$fresh/.idesk-installed"
    case_name=completed-without-database
    reject idesk_select_storage "$fresh"
    rm "$fresh/.idesk-installed"
    printf db > "$DB_DATABASE"
    mkdir "$RD_DIR"
    head -c 64 /dev/zero | base64 | tr -d '\n' > "$RD_DIR/id_ed25519"
    idesk_select_storage "$fresh"
    [ "$_initial_peers" = 1 ]
    touch "$RD_DIR/db_v2.sqlite3"
    idesk_select_storage "$fresh"
    [ "$_initial_peers" = 1 ]
    printf header > "$RD_DIR/db_v2.sqlite3"
    idesk_select_storage "$fresh"
    [ "$_initial_peers" = 1 ]
    printf foreign > "$RD_DIR/db_v2.sqlite3"
    case_name=interrupted-first-boot-foreign-peer-database
    reject idesk_select_storage "$fresh"
    : > "$RD_DIR/db_v2.sqlite3"
    touch "$fresh/.idesk-installed"
    case_name=completed-with-empty-peer-database
    reject idesk_select_storage "$fresh"
    case_name=change-mode-with-stale-embedded-marker
    EMBEDDED=0 reject idesk_select_storage "$fresh"
    # A completed install has no remaining first-boot marker. Only then
    # can a console-only start ignore the absent embedded database.
    rm "$fresh/.idesk-initializing"
    EMBEDDED=0 idesk_select_storage "$fresh"
    committed_restore=1 idesk_select_storage "$fresh"
    [ "$_initial_peers" = 0 ]
)
(
    _peers="$root/wait.sqlite"
    _marker="$root/wait.init"
    _installed="$root/wait.done"
    _external_db=0
    printf starting > "$_marker"
    printf header > "$_peers"
    elapsed=0
    calls=0
    publish=0
    sleep() {
        calls=$((calls + 1))
        [ "$calls" -lt 40 ] || exit 1
        elapsed=$((elapsed + $1))
        if [ "$publish" = 1 ] && [ "$elapsed" -ge 15 ]; then printf peers > "$_peers"; fi
    }
    if idesk_finish_first_boot 2>"$root/wait.log"; then exit 1; fi
    grep -q 'First boot is incomplete' "$root/wait.log"
    [ "$elapsed" -eq 120 ] && [ "$calls" -eq 32 ] || exit 1
    [ -s "$_marker" ] && [ ! -e "$_installed" ] || exit 1
    elapsed=0
    calls=0
    publish=1
    idesk_finish_first_boot
    [ "$elapsed" -eq 15 ] && [ "$calls" -eq 11 ] || exit 1
    [ ! -e "$_marker" ] && [ -e "$_installed" ] || exit 1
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
    case_name=missing-peer-db-auto
    reject idesk_select_storage "$root"
    touch "$root/rustdesk/db_v2.sqlite3"
    case_name=empty-peer-db-auto
    reject idesk_select_storage "$root"
    case_name=invalid-peer-sidecar
    ln -s "$root/idesk.sqlite" "$root/rustdesk/db_v2.sqlite3-journal"
    reject idesk_select_storage "$root"
    rm "$root/rustdesk/db_v2.sqlite3-journal"
    for contents in header foreign; do
        printf '%s' "$contents" > "$root/rustdesk/db_v2.sqlite3"
        case_name=wrong-peer-db
        reject idesk_select_storage "$root"
        IDESK_INSTALL_MODE=upgrade reject idesk_select_storage "$root"
        committed_restore=1 idesk_select_storage "$root"
        [ "$_initial_peers" = 0 ]
    done
    : > "$root/rustdesk/db_v2.sqlite3"
    IDESK_INSTALL_MODE=upgrade
    case_name=empty-peer-db-upgrade
    reject idesk_select_storage "$root"
    rm "$root/rustdesk/db_v2.sqlite3"
    case_name=missing-peer-db-upgrade
    reject idesk_select_storage "$root"
)
printf peers > "$root/rustdesk/db_v2.sqlite3"
(
    # Mock only the CLI boundary. The Server integration tests exercise its INI parser.
    mkdir "$root/bin"
    cat > "$root/bin/idesk-utils" <<'SH'
#!/bin/sh
set -eu
case "$1" in
    --help)
        if [ "${OLD_SERVER:-}" != 1 ]; then echo '    check-config [hbbs|hbbr]    Validate settings'; fi
        exit 1 ;;
    check-config)
        [ "$#" = 2 ] && [ "$2" = hbbs ] && [ "$PWD" = "$EXPECTED_DIR" ] && [ "$IDESK_MANAGED_SERVER" = 1 ] &&
            [ "$IDESK_SERVER_SECRET" = fixture ] && [ "$IDESK_CONSOLE_URL" = http://localhost ] &&
            [ "$CORTENDESK_SERVER_SECRET" = "$IDESK_SERVER_SECRET" ] && [ "$CORTENDESK_CONSOLE_URL" = "$IDESK_CONSOLE_URL" ] &&
            [ "$IDESK_POLICY_INTERVAL" = 15 ] && [ "$CORTENDESK_POLICY_INTERVAL" = 15 ] &&
            [ "$(cat .env)" = compatible ] ;;
    *) exit 1 ;;
esac
SH
    chmod +x "$root/bin/idesk-utils"
    export PATH="$root/bin:$PATH" IDESK_SERVER_SECRET=fixture IDESK_CONSOLE_URL=http://localhost
    # During upgrades, the new interval takes precedence over a stale alias.
    export IDESK_POLICY_INTERVAL=15 CORTENDESK_POLICY_INTERVAL=30
    idesk_import_settings
    export EXPECTED_DIR="$root/rustdesk"
    printf compatible > "$EXPECTED_DIR/.env"
    idesk_check_server_config "$EXPECTED_DIR"
    [ "$IDESK_MANAGED_SERVER" = 1 ]
    [ "$CORTENDESK_POLICY_INTERVAL" = 15 ]
    printf conflict > "$EXPECTED_DIR/.env"
    case_name=managed-server-conflict
    reject idesk_check_server_config "$EXPECTED_DIR"
    export OLD_SERVER=1
    if (idesk_check_server_config "$EXPECTED_DIR") 2>"$root/warning"; then exit 1; fi
    grep -q 'managed relay support' "$root/warning"
    if grep -q 'fixture' "$root/warning"; then exit 1; fi
    [ "$(cat "$EXPECTED_DIR/.env")" = conflict ]
    rm "$EXPECTED_DIR/.env"
)
for item in id_ed25519 id_ed25519.pub db_v2.sqlite3; do
    printf partial > "$root/rustdesk/$item.restore"
    case_name=unverified-legacy-restore
    reject idesk_select_storage "$root"
    rm "$root/rustdesk/$item.restore"
done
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
