#!/bin/sh
# Sourced before any key, directory or SQLite database can be created.
idesk_error() {
    printf '[idesk] %s\n' "$1" >&2
    exit 1
}

# Restrict aliases to the settings used by the container. Laravel resolves
# its own remaining settings in IDeskEnvironment, including non-Docker installs.
idesk_import_settings() {
    for _suffix in HTTP_PORT HBBS_PORT HBBR_PORT LOG_LEVEL INSTALL_MODE PRIVATE_KEY_FILE \
        EMBEDDED_SERVER EMBEDDED_HBBS EMBEDDED_HBBR \
        SERVER_SECRET CONSOLE_URL POLICY_INTERVAL ID_SERVER RELAY_SERVER PUBLIC_KEY \
        WS_TRUSTED_PROXIES BACKUPS_PATH DOWNLOADS_PATH DOWNLOADS_MAX_MB \
        DOWNLOADS_MAX_KB FPM_MAX_CHILDREN NGINX_WORKER_CONNECTIONS SERVER_DIR WS_HOST
    do
        _new="IDESK_$_suffix"
        case "$_suffix" in
            SERVER_DIR) _old=CORTENDESK_RUSTDESK_DIR ;;
            WS_HOST) _old=RUSTDESK_WS_HOST ;;
            *) _old="CORTENDESK_$_suffix" ;;
        esac
        _prior="$(printenv "$_old" || :)"
        [ -n "$_prior" ] || continue
        _current="$(printenv "$_new" || :)"
        if [ "$_suffix" = SERVER_DIR ]; then
            _prior=${_prior%/}
            _current=${_current%/}
        fi
        if [ -z "$_current" ]; then
            export "$_new=$_prior"
        elif [ "$_current" != "$_prior" ]; then
            case "$_suffix" in
                SERVER_DIR|PRIVATE_KEY_FILE|PUBLIC_KEY|SERVER_SECRET|CONSOLE_URL|INSTALL_MODE)
                    idesk_error "Conflicting $_new and $_old. Specify one value." ;;
            esac
        fi
    done
    unset _new _old _prior _current _suffix
}

_is_uint() { case "$1" in ''|*[!0-9]*) return 1 ;; *) return 0 ;; esac; }

idesk_boolean() {
    case "$(printf '%s' "$2" | tr 'A-Z' 'a-z')" in
        1|true|yes|on) printf true ;;
        0|false|no|off) printf false ;;
        *) idesk_error "Expected a boolean value for $1." ;;
    esac
}

# EMBEDDED controls the ID key, peer database and committed restore batches.
# The old switch remains the default for each independently selected role.
idesk_configure_roles() {
    IDESK_EMBEDDED_SERVER="$(idesk_boolean IDESK_EMBEDDED_SERVER "${IDESK_EMBEDDED_SERVER:-true}")" || exit 1
    IDESK_EMBEDDED_HBBS="$(idesk_boolean IDESK_EMBEDDED_HBBS "${IDESK_EMBEDDED_HBBS:-$IDESK_EMBEDDED_SERVER}")" || exit 1
    IDESK_EMBEDDED_HBBR="$(idesk_boolean IDESK_EMBEDDED_HBBR "${IDESK_EMBEDDED_HBBR:-$IDESK_EMBEDDED_SERVER}")" || exit 1
    case "$IDESK_EMBEDDED_HBBS:$IDESK_EMBEDDED_HBBR" in
        true:true) EMBEDDED=1; RELAY_EMBEDDED=1 ;;
        true:false) EMBEDDED=1; RELAY_EMBEDDED=0 ;;
        false:false) EMBEDDED=0; RELAY_EMBEDDED=0 ;;
        *) idesk_error 'IDESK_EMBEDDED_HBBR requires IDESK_EMBEDDED_HBBS. Use the standalone relay image for a separate host.' ;;
    esac
    export IDESK_EMBEDDED_SERVER IDESK_EMBEDDED_HBBS IDESK_EMBEDDED_HBBR
}

# Check the whole port layout before touching /data. The ID server and
# relay each listen for WebSocket connections two ports above their base.
# The ID server also uses the preceding port for NAT tests and its console.
idesk_configure_ports() {
    IDESK_HBBS_PORT="${IDESK_HBBS_PORT:-21116}"
    IDESK_HBBR_PORT="${IDESK_HBBR_PORT:-21117}"
    IDESK_HTTP_PORT="${IDESK_HTTP_PORT:-8080}"
    for _p in "$IDESK_HBBS_PORT" "$IDESK_HBBR_PORT"; do
        # Shell arithmetic treats a leading zero as octal.
        if ! _is_uint "$_p" || [ "${#_p}" -gt 5 ] || [ "${_p#0}" != "$_p" ]; then
            idesk_error 'IDESK_HBBS_PORT and IDESK_HBBR_PORT must be decimal ports without leading zeros.'
        fi
    done
    [ "$IDESK_HBBS_PORT" -ge 3 ] && [ "$IDESK_HBBS_PORT" -le 65533 ] ||
        idesk_error 'IDESK_HBBS_PORT must be in 3-65533.'
    [ "$IDESK_HBBR_PORT" -ge 1 ] && [ "$IDESK_HBBR_PORT" -le 65533 ] ||
        idesk_error 'IDESK_HBBR_PORT must be in 1-65533.'
    _is_uint "$IDESK_HTTP_PORT" && [ "$IDESK_HTTP_PORT" -ge 1 ] && [ "$IDESK_HTTP_PORT" -le 65535 ] ||
        idesk_error 'IDESK_HTTP_PORT must be in 1-65535.'

    IDESK_HBBS_WS_PORT=$((IDESK_HBBS_PORT + 2))
    IDESK_HBBR_WS_PORT=$((IDESK_HBBR_PORT + 2))
    # Include php-fpm on 9000. Keep comparing HTTP numerically for older
    # deployments that used leading zeros in the console port.
    _ports=' '
    set -- 9000
    if [ "${EMBEDDED:-1}" = 1 ]; then
        set -- "$@" "$((IDESK_HBBS_PORT - 1))" "$IDESK_HBBS_PORT" "$IDESK_HBBS_WS_PORT"
    fi
    if [ "${RELAY_EMBEDDED:-1}" = 1 ]; then
        set -- "$@" "$IDESK_HBBR_PORT" "$IDESK_HBBR_WS_PORT"
    fi
    for _p in "$@"; do
        if [ "$IDESK_HTTP_PORT" -eq "$_p" ]; then
            idesk_error "IDESK_HTTP_PORT conflicts with a reserved port ($_p)."
        fi
        case "$_ports" in
            *" $_p "*) idesk_error "IDESK_HBBS_PORT and IDESK_HBBR_PORT must not overlap each other or php-fpm on port 9000 (conflict on $_p)." ;;
        esac
        _ports="$_ports$_p "
    done
    unset _p _ports
    export IDESK_HTTP_PORT IDESK_HBBS_PORT IDESK_HBBR_PORT IDESK_HBBS_WS_PORT IDESK_HBBR_WS_PORT
}

# Only Web + ID has no relay upstream. The old Web-only deployment still
# bridges both sockets to its external host, even though no local ports open.
idesk_configure_bridge() {
    if [ "$EMBEDDED" = 1 ]; then
        IDESK_WS_HOST=127.0.0.1
    elif [ -z "${IDESK_WS_HOST:-}" ]; then
        _id_server="${IDESK_ID_SERVER:-127.0.0.1}"
        case "$_id_server" in
            \[*\]*) IDESK_WS_HOST="${_id_server%%\]*}]" ;;
            *) IDESK_WS_HOST="${_id_server%%:*}" ;;
        esac
    fi
    case "$IDESK_WS_HOST" in
        ''|*[[:space:]]*) idesk_error 'Invalid IDESK_WS_HOST. Supply a hostname or an IP address without a port.' ;;
    esac
    printf '%s\n' "$IDESK_WS_HOST" | grep -Eq '^([A-Za-z0-9_][A-Za-z0-9_.-]*|\[[0-9a-fA-F.:]+\])$' ||
        idesk_error 'Invalid IDESK_WS_HOST. Enclose IPv6 addresses in square brackets.'
    if [ "$EMBEDDED" = 1 ] && [ "$RELAY_EMBEDDED" = 0 ]; then
        IDESK_RELAY_WS_ROUTE='return 503;'
    else
        IDESK_RELAY_WS_ROUTE='proxy_pass http://$rd_ws_host:'"$IDESK_HBBR_WS_PORT"'/;'
    fi
    export IDESK_WS_HOST IDESK_RELAY_WS_ROUTE
}

# Let the server's INI parser validate the exact directory used by Supervisor.
# Keep the marker in the environment so hbbs repeats the check at start.
idesk_check_server_config() {
    export IDESK_MANAGED_SERVER=1
    # Preflight and hbbs must see the same aliases and policy interval.
    export CORTENDESK_CONSOLE_URL="$IDESK_CONSOLE_URL" CORTENDESK_SERVER_SECRET="$IDESK_SERVER_SECRET"
    if [ -n "${IDESK_POLICY_INTERVAL:-}" ]; then export CORTENDESK_POLICY_INTERVAL="$IDESK_POLICY_INTERVAL"; fi
    command -v idesk-utils >/dev/null 2>&1 || idesk_error 'Missing idesk-utils for the embedded server.'
    (idesk-utils --help || :) | grep -Fq 'check-config [hbbs|hbbr]' ||
        idesk_error 'This installation requires an iDesk Server image with managed relay support.'
    (cd "$1" && idesk-utils check-config hbbs) ||
        idesk_error 'Embedded server configuration refused. Check the server directory and deployment settings.'
}

# Keep partial key material out of the live path even if the process dies.
idesk_write_private() (
    umask 077
    _temp=$(mktemp "$1.tmp.XXXXXX") || exit 1
    trap 'rm -f "$_temp"' EXIT
    printf '%s' "$2" > "$_temp" && [ -s "$_temp" ] && mv -f "$_temp" "$1"
)

idesk_begin_install() {
    if [ -n "$_new_install" ]; then
        idesk_write_private "$1/.idesk-initializing" "$_new_install"
    fi
}

idesk_check_marker() {
    if [ -e "$1" ] || [ -L "$1" ]; then
        [ -f "$1" ] && [ ! -L "$1" ] && [ "$(cat "$1")" = "$2" ] ||
            idesk_error 'Incomplete installation differs from this configuration. Check the mounted volume.'
    fi
}

idesk_check_id() {
    [ "${#1}" = 64 ] || idesk_error 'Missing console database identifier.'
    case "$1" in *[!0-9a-f]*) idesk_error 'Invalid console database identifier.' ;; esac
}

# External databases can outlive the data volume. Inspect the same connection
# that migrations will use, before generating a server identity or APP_KEY.
idesk_check_database() {
    _external_existing=0
    _external_partial=0
    _console_id=
    _external_db=0
    if [ "${DB_CONNECTION:-sqlite}" = sqlite ] && [ -z "${DB_URL:-}" ]; then
        return 0
    fi
    _attempt=0
    until _state="$(php artisan idesk:inspect-console-database --with-target --no-interaction)"; do
        _attempt=$((_attempt + 1))
        [ "$_attempt" -lt 30 ] || idesk_error 'Cannot inspect the external console database. Check the connection and permissions.'
        sleep 5
    done
    case "$_state" in
        existing:*) _external_existing=1 ;;
        partial:*) _external_existing=1; _external_partial=1 ;;
        foreign:*) idesk_error 'External database does not contain the expected console tables and migration history. Check the database before starting.' ;;
        empty:*) ;;
        sqlite)
            [ "${DB_CONNECTION:-sqlite}" = sqlite ] || idesk_error 'DB_URL conflicts with the configured external database.'
            return 0 ;;
        *) idesk_error 'Unexpected console database inspection result.' ;;
    esac
    # Laravel also accepts a DB_URL with its own driver.
    _target=${_state#*:}
    case "$_target" in
        *:*)
            _console_id=${_target#*:}
            _target=${_target%%:*}
            idesk_check_id "$_console_id" ;;
    esac
    idesk_check_id "$_target"
    _external_db=1
}

idesk_container_root() {
    [ "${IDESK_DOCKER:-0}" = 1 ] && [ "$(id -u)" = 0 ]
}

idesk_own_private_file() {
    [ ! -L "$1" ] || idesk_error 'Unexpected symlink in database or server storage.'
    [ -e "$1" ] || return 0
    [ -f "$1" ] && [ "$(stat -c %h -- "$1")" = 1 ] ||
        idesk_error 'Expected a regular database or server file with a single link.'
    chown -h www-data:www-data -- "$1" || idesk_error 'Cannot set database or server file owner.'
}

# A committed restore can be the only surviving copy of the peer database.
# Its directory is private (0700) and may already be partially consumed.
idesk_prepare_server_storage() {
    [ ! -L "$1" ] || idesk_error 'Unexpected server directory symlink.'
    [ -e "$1" ] || return 0
    [ -d "$1" ] || idesk_error 'Expected a server directory.'
    chown -h www-data:www-data "$1" || idesk_error 'Cannot set server directory owner.'
    for _entry in "$1"/* "$1"/.[!.]* "$1"/..?*; do
        [ ! -L "$_entry" ] || idesk_error 'Unexpected link in server storage.'
        [ -e "$_entry" ] || continue
        case "${_entry##*/}" in
            .idesk-restore-*)
                [ -d "$_entry" ] || idesk_error 'Expected a restore directory.'
                chown -h www-data:www-data "$_entry" || idesk_error 'Cannot set restore directory owner.'
                for _member in "$_entry"/* "$_entry"/.[!.]* "$_entry"/..?*; do
                    idesk_own_private_file "$_member"
                done ;;
            *)
                if [ ! -d "$_entry" ]; then idesk_own_private_file "$_entry"; fi ;;
        esac
    done
}

idesk_peer_state() {
    _peer_path=$1
    set --
    if idesk_container_root; then set -- su-exec www-data; fi
    "$@" php -r '
        require "/app/vendor/autoload.php";
        echo App\Services\Backups\ServerRestore::peerState($argv[1]);
    ' "$_peer_path"
}

idesk_select_storage() {
    _root=$1
    case "${IDESK_INSTALL_MODE:-auto}" in
        auto|upgrade) ;;
        *) idesk_error 'IDESK_INSTALL_MODE must be auto or upgrade.' ;;
    esac

    _resume=0
    _new_install=
    _marker="$_root/.idesk-initializing"
    _installed="$_root/.idesk-installed"
    [ ! -L "$_installed" ] || idesk_error 'Invalid installation marker. Check the data volume.'
    if [ "${_external_existing:-0}" = 1 ] || [ "${IDESK_INSTALL_MODE:-auto}" = upgrade ] || [ -e "$_root/.app_key" ] ||
        [ -e "$_root/.server_secret" ] || [ -e "$_root/.idesk-installed" ]; then
        _resume=1
    fi
    if [ "${_external_db:-0}" = 1 ]; then
        _expected="external:$EMBEDDED:$_target"
        idesk_check_marker "$_marker" "$_expected"
        if [ -s "$_installed" ] && { [ -z "$_console_id" ] || [ "$(cat "$_installed")" != "external:$_console_id" ]; }; then
            idesk_error 'The external console database belongs to a different installation. Check the database and data volume.'
        fi
        if [ "$_external_partial" = 1 ] && { [ "${IDESK_INSTALL_MODE:-auto}" = upgrade ] ||
            [ -e "$_installed" ] || [ ! -f "$_marker" ]; }; then
            idesk_error 'Incomplete external console schema. Only a matching interrupted first installation can resume.'
        fi
        if [ "$_external_existing" = 0 ]; then
            # A standalone hbbs directory can be adopted by a new console.
            # An existing console must never silently initialize a replacement DB.
            if [ "${IDESK_INSTALL_MODE:-auto}" = upgrade ] || [ -e "$_root/.idesk-installed" ] ||
                [ -L "$_root/.idesk-installed" ] || [ -e "$_root/idesk.sqlite" ] ||
                [ -e "$_root/cortendesk.sqlite" ] || { [ "$_resume" = 1 ] && [ ! -f "$_marker" ]; }; then
                idesk_error 'Existing installation has an empty external console database. Check the database and both mounted volumes.'
            fi
            _resume=0
            if [ ! -f "$_marker" ]; then _new_install=$_expected; fi
        fi
    elif [ "${DB_CONNECTION:-sqlite}" = sqlite ]; then
        # Only a local install has an empty marker. A previous SQLite file
        # can still be on the volume after a migration to another driver.
        [ ! -s "$_installed" ] ||
            idesk_error 'This volume is bound to an external console database. Restore DB_CONNECTION or DB_URL before starting.'
        if [ -z "${DB_DATABASE:-}" ]; then
            DB_DATABASE="$_root/idesk.sqlite"
            if [ -e "$_root/cortendesk.sqlite" ]; then
                [ ! -e "$DB_DATABASE" ] || idesk_error 'Two console databases found. Set DB_DATABASE to the intended database.'
                DB_DATABASE="$_root/cortendesk.sqlite"
            fi
        fi
        export DB_DATABASE
        # Only an explicitly marked, uncompleted install can resume with
        # an empty DB. Never infer this from a missing file on an old volume.
        idesk_check_marker "$_marker" "$EMBEDDED:$DB_DATABASE"
        if [ -s "$DB_DATABASE" ]; then
            _resume=1
        elif [ -f "$_marker" ] && [ "${IDESK_INSTALL_MODE:-auto}" = auto ] &&
            [ ! -e "$_root/.idesk-installed" ] && [ ! -e "$_root/cortendesk.sqlite" ] &&
            [ ! -e "$_root/rustdesk" ] && [ ! -e "$_root/idesk-server/db_v2.sqlite3" ] &&
            [ ! -e "$_root/idesk-server/policy_snapshot.json" ] && [ ! -L "$DB_DATABASE" ]; then
            _resume=0
        elif [ "$_resume" = 1 ] || [ -e "$_root/cortendesk.sqlite" ] || [ -e "$_root/idesk.sqlite" ]; then
            idesk_error 'Existing installation has no usable SQLite database. Check DB_DATABASE and the mounted volume.'
        elif [ ! -e "$DB_DATABASE" ] && [ ! -L "$DB_DATABASE" ] &&
            [ ! -e "$_root/rustdesk" ] && [ ! -e "$_root/idesk-server" ]; then
            _new_install="$EMBEDDED:$DB_DATABASE"
        fi
    fi
    if [ "$_resume" = 1 ] && [ -z "${APP_KEY:-}" ] && [ ! -s "$_root/.app_key" ]; then
        idesk_error 'Existing installation needs its original APP_KEY or .app_key file.'
    fi
    if [ -n "${APP_KEY:-}" ] && [ -s "$_root/.app_key" ] && [ "$APP_KEY" != "$(cat "$_root/.app_key")" ]; then
        idesk_error 'APP_KEY differs from the persisted key. Verify the original deployment.'
    fi
    # The peer restore check below already opens the console as www-data.
    if idesk_container_root && [ "${_external_db:-0}" = 0 ] && [ "${DB_CONNECTION:-sqlite}" = sqlite ]; then
        for _db_file in "$DB_DATABASE" "$DB_DATABASE-journal" "$DB_DATABASE-wal" "$DB_DATABASE-shm"; do
            idesk_own_private_file "$_db_file"
        done
    fi
    [ "$EMBEDDED" = 1 ] || return 0

    RD_DIR="$_root/idesk-server"
    if [ -d "$_root/rustdesk" ]; then
        [ ! -e "$RD_DIR" ] || idesk_error 'Both server directories exist. Verify the intended identity offline.'
        RD_DIR="$_root/rustdesk"
    fi
    # Keep Supervisor, backup/restore, relay settings and the running server
    # on the SAME volume. Do not chown an arbitrary path supplied by an env var.
    if [ -n "${IDESK_SERVER_DIR:-}" ] && [ "${IDESK_SERVER_DIR%/}" != "$RD_DIR" ]; then
        idesk_error 'Server directory differs from the detected installation. Check IDESK_SERVER_DIR and the mounts.'
    fi
    [ ! -L "$RD_DIR" ] || idesk_error 'Mount the server directory directly instead of using a symlink.'
    if [ "$_resume" = 1 ] && [ -z "${IDESK_SERVER_SECRET:-}" ] && [ ! -s "$_root/.server_secret" ]; then
        idesk_error 'Supply the previous IDESK_SERVER_SECRET or restore .server_secret.'
    fi
    if [ -n "${IDESK_SERVER_SECRET:-}" ] && [ -s "$_root/.server_secret" ] &&
        [ "$IDESK_SERVER_SECRET" != "$(cat "$_root/.server_secret")" ]; then
        idesk_error 'Server link secret differs from the persisted value. Verify the original deployment.'
    fi
    # Old versions wrote partial copies directly under these names. They
    # carry no proof that the corresponding console transaction committed.
    for _file in id_ed25519 id_ed25519.pub db_v2.sqlite3; do
        if [ -e "$RD_DIR/$_file.restore" ] || [ -L "$RD_DIR/$_file.restore" ]; then
            idesk_error 'Unverified legacy .restore files found. Preserve them offline, check the original snapshot and restore again from the archive.'
        fi
    done
    if idesk_container_root; then idesk_prepare_server_storage "$RD_DIR"; fi
    _private="$RD_DIR/id_ed25519"
    if [ -n "${IDESK_PRIVATE_KEY_FILE:-}" ]; then
        [ -s "$IDESK_PRIVATE_KEY_FILE" ] && [ -r "$IDESK_PRIVATE_KEY_FILE" ] ||
            idesk_error 'Check IDESK_PRIVATE_KEY_FILE.'
        if [ -s "$_private" ] && [ "$(tr -d ' \r\n' < "$_private")" != "$(tr -d ' \r\n' < "$IDESK_PRIVATE_KEY_FILE")" ]; then
            idesk_error 'Mounted private key conflicts with the current or staged server identity.'
        fi
        _private=$IDESK_PRIVATE_KEY_FILE
    fi
    if [ -e "$_private" ]; then
        _encoded="$(tr -d ' \r\n' < "$_private")"
        if [ "$(printf '%s' "$_encoded" | base64 -d 2>/dev/null | wc -c)" -ne 64 ] ||
            [ "$(printf '%s' "$_encoded" | base64 -d 2>/dev/null | base64 | tr -d '\n')" != "$_encoded" ]; then
            idesk_error 'Invalid existing server identity. Restore its key before starting.'
        fi
        unset _encoded
        if [ -n "${IDESK_PUBLIC_KEY:-}" ] && [ "$(tr -d ' \r\n' < "$_private" | base64 -d | tail -c 32 | base64 | tr -d '\n')" != "$IDESK_PUBLIC_KEY" ]; then
            idesk_error 'Advertised public key does not match this installation.'
        fi
    elif [ "$_resume" = 1 ] || [ -n "${IDESK_PUBLIC_KEY:-}" ] || [ -e "$RD_DIR/id_ed25519.pub" ] ||
        [ -e "$RD_DIR/db_v2.sqlite3" ] || [ -e "$RD_DIR/policy_snapshot.json" ]; then
        idesk_error 'Missing server identity. Restore the previous key or specify IDESK_PRIVATE_KEY_FILE.'
    fi
    _peers="$RD_DIR/db_v2.sqlite3"
    if [ -L "$_peers" ] || { [ -e "$_peers" ] && [ ! -f "$_peers" ]; }; then
        idesk_error 'Invalid peer database path. Check the mounted server directory.'
    fi
    for _suffix in -wal -shm -journal; do
        _sidecar="$_peers$_suffix"
        if [ -L "$_sidecar" ] || { [ -e "$_sidecar" ] && [ ! -f "$_sidecar" ]; }; then
            idesk_error 'Invalid peer database sidecar. Check the mounted server directory.'
        fi
    done
    _initial_peers=0
    _peer_state=empty
    if [ -s "$_peers" ]; then
        _peer_state="$(idesk_peer_state "$_peers")" || idesk_error 'Cannot inspect the peer database.'
        [ "$_peer_state" != ready ] || return 0
    fi
    if [ "$_peer_state" = empty ]; then
        # The console migrations can finish before hbbs has ever started.
        # A completed installation takes priority over a stale retry marker.
        if { [ "$_resume" = 0 ] && [ ! -s "$_peers" ]; } || { [ "${IDESK_INSTALL_MODE:-auto}" = auto ] && [ -f "$_marker" ] &&
            [ ! -e "$_installed" ] && [ -s "$RD_DIR/id_ed25519" ] && [ ! -e "$RD_DIR/policy_snapshot.json" ]; }; then
            _initial_peers=1
            return 0
        fi
    fi
    # Only a committed restore can replace a missing or mis-mounted DB.
    if ! IDESK_AS_ROOT=0 IDESK_SERVER_DIR="$RD_DIR" php artisan idesk:apply-server-restore --check-peer-restore --no-interaction; then
        if [ "$_peer_state" = invalid ] && [ -s "$_peers-journal" ]; then
            idesk_error 'Could not verify the peer database with a pending journal. Keep the database and journal together and verify recovery on an offline copy.'
        fi
        [ ! -s "$_peers" ] || idesk_error 'Invalid peer database schema. Check the mounted server directory before starting.'
        idesk_error 'Missing or empty peer database. Restore the original server directory before starting.'
    fi
}

idesk_finish_install() {
    if [ "$_external_db" = 1 ]; then
        idesk_check_id "$_console_id"
        idesk_write_private "$_installed" "external:$_console_id"
    else
        touch "$_installed"
    fi
    rm -f "$_marker"
}

# A SQLite header can precede the first table. Poll in the background while
# supervisord starts hbbs. Keep the resume marker on timeout.
idesk_finish_first_boot() {
    _waited=0
    while [ ! -s "$_peers" ] || [ "$(idesk_peer_state "$_peers")" != ready ]; do
        if [ "$_waited" -ge 120 ]; then
            echo '[idesk] WARNING: Timed out waiting for the peer database. First boot is incomplete. Check idesk-hbbs logs and restart the container to retry.' >&2
            return 1
        fi
        _pause=1
        if [ "$_waited" -ge 10 ]; then _pause=5; fi
        sleep "$_pause"
        _waited=$((_waited + _pause))
    done
    idesk_finish_install
}
