#!/bin/sh
# iDesk container bootstrap: bring up the ID server and relay, render the
# nginx config, ensure APP_KEY and database exist, migrate, cache, then hand
# off to supervisord.
set -e
cd /app

# artisan switches to www-data when run as root in this image (see artisan);
# the setup below needs root. Unset again before supervisord starts.
export IDESK_AS_ROOT=1
. /app/docker/installation.sh
idesk_import_settings
idesk_configure_roles
idesk_configure_ports
idesk_configure_bridge

# Validate the forwarding boundary before touching the data volume. This
# list is separate from the bridge-to-server hop (IDESK_WS_TRUSTED_PROXIES).
php -r '
    require "vendor/autoload.php";
    if (getenv("IDESK_EMBEDDED_HBBS") === "false") {
        App\Services\RelayAddress::host(getenv("IDESK_WS_HOST"));
    }
    $raw = getenv("TRUSTED_PROXIES");
    echo App\Support\TrustedProxies::nginx($raw === false ? null : $raw);
' > /etc/nginx/idesk-proxies.conf

# --- file descriptors --------------------------------------------------------
# Many Docker hosts start containers with a soft limit of 1024 open files and a
# much higher hard limit. 1024 is too few once a few hundred devices connect:
# nginx fails accept4() with EMFILE and hbbr runs out of sockets. Raise the soft
# limit toward the hard one here, before supervisord starts, so every process
# inherits it. Never above the hard limit (that needs CAP_SYS_RESOURCE) and
# never lower than what the container already has.
_fd_want=65536
_fd_hard="$(ulimit -Hn)"
if _is_uint "$_fd_hard" && [ "$_fd_hard" -lt "$_fd_want" ]; then
    _fd_want="$_fd_hard"
fi
_fd_soft="$(ulimit -Sn)"
if _is_uint "$_fd_soft" && [ "$_fd_soft" -lt "$_fd_want" ]; then
    ulimit -Sn "$_fd_want" 2>/dev/null || true
fi
FD_LIMIT="$(ulimit -Sn)"
if _is_uint "$FD_LIMIT" && [ "$FD_LIMIT" -lt 4096 ]; then
    echo "[idesk] WARNING: only $FD_LIMIT open files allowed (hard limit $_fd_hard)."
    echo "[idesk]          Larger fleets need more: docker run --ulimit nofile=65536:65536"
fi

# --- log level ---------------------------------------------------------------
# One knob for the console (LOG_LEVEL), hbbs/hbbr (RUST_LOG) and php-fpm's
# per-request access log. LOG_LEVEL or RUST_LOG set explicitly still wins.
# hbbs/hbbr only know off, error, warn, info, debug and trace, and an unknown
# word there silences them, so map onto those. Their debug is limited to the
# servers' own modules: a global debug adds HTTP client chatter every 5 seconds.
_fpm_access=/proc/self/fd/2
if [ -n "${IDESK_LOG_LEVEL:-}" ]; then
    _ll="$(echo "$IDESK_LOG_LEVEL" | tr 'A-Z' 'a-z')"
    case "$_ll" in
        debug)                    _rl=info,idesk_server=debug,idesk_hbbs=debug,idesk_hbbr=debug,hbbs=debug,hbbr=debug,hbb_common=debug ;;
        info|notice)              _rl=info ;;
        warn|warning)             _ll=warning; _rl=warn ;;
        error|critical|alert|emergency) _rl=error ;;
        *)
            echo "[idesk] WARNING: IDESK_LOG_LEVEL='$IDESK_LOG_LEVEL' is not one of debug, info, notice, warning, error, critical; ignoring it"
            _ll="" ;;
    esac
    if [ -n "$_ll" ]; then
        export LOG_LEVEL="${LOG_LEVEL:-$_ll}"
        export RUST_LOG="${RUST_LOG:-$_rl}"
        # One line per PHP request is info-level output.
        case "$_rl" in warn|error) _fpm_access=/dev/null ;; esac
    fi
fi

# --- /data ownership ----------------------------------------------------------
# A named volume starts out with the image's ownership (www-data). A host
# folder mounted at /data does not: Docker creates it root-owned. SQLite keeps
# its journal beside the database, so every write then failed with "attempt to
# write a readonly database" and login returned a 500 (issue #131).
mkdir -p /data
chown www-data:www-data /data

# Web and the health scheduler share transient metrics outside /data backups.
_runtime=/app/storage/framework/relay_runtime
[ ! -L "$_runtime" ] || idesk_error 'Unexpected symlink at the relay runtime cache.'
mkdir -p "$_runtime"
chmod 0700 "$_runtime"
chown www-data:www-data "$_runtime"

# --- the embedded ID server and relay ----------------------------------------
# A restarted container may have cached the previous paths or credentials.
rm -f /app/bootstrap/cache/config.php
rm -f /etc/supervisor.d/idesk-server.conf /etc/supervisor.d/idesk-hbbs.conf /etc/supervisor.d/idesk-hbbr.conf
export IDESK_RELAY_SERVER_DERIVED=0
idesk_check_database
idesk_select_storage /data
# Verify the selected SQLite files before writing the installation marker.
if [ "$_external_db" = 0 ]; then
    for _f in "$DB_DATABASE" "$DB_DATABASE-journal" "$DB_DATABASE-wal" "$DB_DATABASE-shm"; do
        [ ! -L "$_f" ] || idesk_error 'Unexpected SQLite file symlink.'
        [ -e "$_f" ] || continue
        [ -f "$_f" ] && [ "$(stat -c %h "$_f")" = 1 ] || idesk_error 'Expected a private SQLite file.'
        chown www-data:www-data "$_f"
    done
fi

idesk_begin_install /data
if [ -z "${APP_KEY:-}" ] && [ -s /data/.app_key ]; then
    APP_KEY="$(cat /data/.app_key)"
    export APP_KEY
fi
# SQLite may create or replace sidecars even during a schema inspection.
# Use the PHP worker identity from the first open, including on copied volumes.
idesk_db_artisan() {
    if [ "$_external_db" = 0 ]; then
        su-exec www-data php artisan "$@"
    else
        php artisan "$@"
    fi
}

# A wrong external schema must not become a fresh console during an upgrade.
if [ "${IDESK_INSTALL_MODE:-auto}" = upgrade ]; then
    idesk_db_artisan migrate:status --no-interaction >/dev/null ||
        idesk_error 'Cannot find an existing migration history. Check the database and its availability before upgrading.'
fi

# The public address clients use to reach this host. Everything below is
# derived from it, so a single APP_URL is enough for a working deployment.
_public_host() {
    _h="${APP_URL:-}"
    _h="${_h#*://}"      # scheme
    _h="${_h%%/*}"       # path
    case "$_h" in
        \[*\]*) echo "${_h%%\]*}]" ;;   # [2001:db8::1]:8080 -> [2001:db8::1]
        *)      echo "${_h%%:*}" ;;
    esac
}

if [ "$EMBEDDED" = 1 ]; then
    HOST="$(_public_host)"
    HOST="${HOST:-127.0.0.1}"

    mkdir -p "$RD_DIR"

    # Check an adopted server .env before changing the identity or restoring data.
    _persist_secret=0
    if [ -z "${IDESK_SERVER_SECRET:-}" ]; then
        if [ -s /data/.server_secret ]; then
            IDESK_SERVER_SECRET="$(cat /data/.server_secret)"
        else
            IDESK_SERVER_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
            _persist_secret=1
        fi
    fi
    export IDESK_SERVER_SECRET
    export IDESK_CONSOLE_URL="${IDESK_CONSOLE_URL:-http://127.0.0.1:$IDESK_HTTP_PORT}"
    idesk_check_server_config "$RD_DIR"

    # A mounted key must agree with the current or restored identity.
    if [ -n "${IDESK_PRIVATE_KEY_FILE:-}" ]; then
        if [ ! -r "$IDESK_PRIVATE_KEY_FILE" ]; then
            echo "[idesk] IDESK_PRIVATE_KEY_FILE=$IDESK_PRIVATE_KEY_FILE is not readable" >&2
            exit 1
        fi
        _sk="$(tr -d ' \r\n' < "$IDESK_PRIVATE_KEY_FILE")"
        if [ "$(printf '%s' "$_sk" | base64 -d 2>/dev/null | wc -c)" -ne 64 ]; then
            echo "[idesk] IDESK_PRIVATE_KEY_FILE does not hold an iDesk private key (base64 of 64 bytes, the content of id_ed25519)" >&2
            exit 1
        fi
        if [ -s "$RD_DIR/id_ed25519" ] && [ "$(tr -d ' \r\n' < "$RD_DIR/id_ed25519")" != "$_sk" ]; then
            idesk_error 'Mounted private key conflicts with the existing server identity.'
        fi
        if [ ! -s "$RD_DIR/id_ed25519" ]; then
            idesk_write_private "$RD_DIR/id_ed25519" "$_sk"
            echo "[idesk] server private key taken from IDESK_PRIVATE_KEY_FILE"
        fi
        chmod 600 "$RD_DIR/id_ed25519"
        unset _sk
    fi

    # Generate the key pair before anything reads it. hbbs would do this on its
    # own first start, but the console caches its config before supervisord runs
    # anything, so the key has to exist by now or the first boot ships an empty
    # one. Keys containing / or : are rejected: they end up in URLs, config
    # strings and command lines, and hbbs skips them for the same reason.
    if [ ! -f "$RD_DIR/id_ed25519" ]; then
        _n=0
        while [ "$_n" -lt 300 ]; do
            _pair="$(idesk-utils genkeypair)"
            _pub="$(echo "$_pair" | awk '/Public Key:/ {print $3}')"
            _sec="$(echo "$_pair" | awk '/Secret Key:/ {print $3}')"
            case "$_pub" in
                *[/:]*) _n=$((_n + 1)); continue ;;
            esac
            break
        done
        case "$_pub" in
            ''|*[/:]*) idesk_error 'Could not generate a usable public key.' ;;
        esac
        [ -n "$_sec" ] || idesk_error 'Key generator returned no private key.'
        # No trailing newline: the key is compared byte for byte, and hbbs
        # writes these files the same way.
        idesk_write_private "$RD_DIR/id_ed25519" "$_sec"
        printf '%s' "$_pub" > "$RD_DIR/id_ed25519.pub"
        chmod 600 "$RD_DIR/id_ed25519"
        echo "[idesk] generated the server key pair in $RD_DIR"
    fi

    # hbbs takes its public key from the private key (the last 32 of its 64
    # bytes) and never reads id_ed25519.pub. An adopted or restored directory
    # can carry a .pub that doesn't match, and clients set up with it get
    # "Key mismatch" (issue #137). Derive the key, and fix the file if needed.
    _derived="$(tr -d ' \r\n' < "$RD_DIR/id_ed25519" | base64 -d 2>/dev/null | tail -c 32 | base64 | tr -d '\n')"
    if [ "$(tr -d ' \r\n' < "$RD_DIR/id_ed25519" | base64 -d 2>/dev/null | wc -c)" -eq 64 ]; then
        if [ "$(tr -d ' \r\n' 2>/dev/null < "$RD_DIR/id_ed25519.pub")" != "$_derived" ]; then
            [ -f "$RD_DIR/id_ed25519.pub" ] && echo "[idesk] WARNING: id_ed25519.pub did not match the private key; replaced it with the key hbbs uses"
            printf '%s' "$_derived" > "$RD_DIR/id_ed25519.pub"
        fi
    else
        idesk_error 'Invalid server identity. Restore the original key before starting.'
    fi

    # Adopting a data directory from a separate hbbs/hbbr install: the files
    # arrive owned by root, and these processes do not run as root.
    chown -R www-data:www-data "$RD_DIR"

    # The link between hbbs and the console: hbbs pulls
    # the device policy with this secret and the console signs web client
    # tickets with it. Generated once into /data, like APP_KEY. hbbs reaches
    # the console over loopback through nginx.
    if [ "$_persist_secret" = 1 ]; then
        idesk_write_private /data/.server_secret "$IDESK_SERVER_SECRET"
        echo "[idesk] generated the server link secret (persisted in the /data volume)"
    fi
    unset _persist_secret

    # Never seed an implicit local relay when that process is off. Preserve
    # explicit addresses so the migration can import them as configured.
    export IDESK_ID_SERVER="${IDESK_ID_SERVER:-$HOST:$IDESK_HBBS_PORT}"
    if [ "$RELAY_EMBEDDED" = 1 ] && [ -z "${IDESK_RELAY_SERVER:-}" ]; then
        export IDESK_RELAY_SERVER="$HOST:$IDESK_HBBR_PORT" IDESK_RELAY_SERVER_DERIVED=1
    fi
    if [ -n "${IDESK_PUBLIC_KEY:-}" ] && [ "$IDESK_PUBLIC_KEY" != "$_derived" ]; then
        idesk_error 'Advertised public key differs from this server identity. Check the mounted volume and IDESK_PUBLIC_KEY.'
    fi
    # Record which key settings the operator supplied before filling defaults.
    # A root-only private key mount can be checked by its public key in PHP.
    IDESK_PUBLIC_KEY_DERIVED=0
    IDESK_MOUNTED_PUBLIC_KEY=
    if [ -z "${IDESK_PUBLIC_KEY:-}" ]; then IDESK_PUBLIC_KEY_DERIVED=1; fi
    if [ -n "${IDESK_PRIVATE_KEY_FILE:-}" ]; then IDESK_MOUNTED_PUBLIC_KEY="$_derived"; fi
    export IDESK_PUBLIC_KEY_DERIVED IDESK_MOUNTED_PUBLIC_KEY
    export IDESK_PUBLIC_KEY="$_derived"
    # Whose X-Forwarded-For hbbs and hbbr believe for a WebSocket client: this
    # container's nginx. Add your proxy if it reaches the WS ports directly.
    export IDESK_WS_TRUSTED_PROXIES="${IDESK_WS_TRUSTED_PROXIES:-127.0.0.1/32}"

    case "$IDESK_RELAY_SERVER_DERIVED:$HOST" in
        1:localhost|1:127.0.0.1)
            echo '[idesk] WARNING: Set APP_URL or IDESK_RELAY_SERVER to a hostname reachable by your clients.'
            ;;
    esac
else
    echo '[idesk] using external ID and relay servers'
fi

# --- backups ------------------------------------------------------------------
# Settings -> Backups writes its archives here, in the /data volume for the
# same reason the installers are. With the embedded server the ID server's
# data directory goes into every backup too (key pair, peer database).
export IDESK_BACKUPS_PATH="${IDESK_BACKUPS_PATH:-/data/backups}"
mkdir -p "$IDESK_BACKUPS_PATH"
# -R: archives written by a root `docker exec` before 1.14 were unreadable to
# the console (listed as "v? unknown", could not be deleted).
chown -R www-data:www-data "$IDESK_BACKUPS_PATH"
chmod 700 "$IDESK_BACKUPS_PATH"
if [ "$EMBEDDED" = 1 ]; then
    export IDESK_SERVER_DIR="$RD_DIR"
fi

# --- uploaded client installers ----------------------------------------------
# System -> Client Downloads writes here. Default it into the /data volume:
# nothing is mounted at /app/storage, so a default under storage/ would silently
# lose every uploaded build the next time the container is recreated.
export IDESK_DOWNLOADS_PATH="${IDESK_DOWNLOADS_PATH:-/data/downloads}"
mkdir -p "$IDESK_DOWNLOADS_PATH"
chown www-data:www-data "$IDESK_DOWNLOADS_PATH"
# nginx sends the files (X-Accel-Redirect); see the internal location in
# nginx.conf.template.
export IDESK_DOWNLOADS_ACCEL=/_idesk_downloads

# Upload ceiling. One variable sizes every layer an installer upload passes
# through: the app's own limit, PHP and nginx. IDESK_DOWNLOADS_MAX_KB is
# the older spelling and still honoured when the MB one is unset.
if [ -n "${IDESK_DOWNLOADS_MAX_MB:-}" ]; then
    _max_mb="$IDESK_DOWNLOADS_MAX_MB"
elif _is_uint "${IDESK_DOWNLOADS_MAX_KB:-}"; then
    _max_mb=$(( (IDESK_DOWNLOADS_MAX_KB + 1023) / 1024 ))
else
    _max_mb=512
fi
if ! _is_uint "$_max_mb" || [ "$_max_mb" -lt 1 ]; then
    echo "[idesk] WARNING: IDESK_DOWNLOADS_MAX_MB='$_max_mb' is not a whole number of MB; using 512"
    _max_mb=512
fi
export IDESK_DOWNLOADS_MAX_MB="$_max_mb"
# Headroom over the app limit: Livewire accepts 1 MB more than it so the
# operator sees iDesk's own message, plus the multipart framing.
export IDESK_UPLOAD_BODY_MB=$((_max_mb + 16))

# Scratch space for an upload in flight. nginx, PHP and Livewire each hold a
# copy of the file while it arrives. In the container's own layer, three copies
# of a multi-gigabyte installer can fill the Docker disk, and the upload then
# fails with nothing in the log (issue #192). Keep them beside the finished
# files instead, on the volume sized for them; Save is then a rename. Emptied
# at boot: no upload in flight survives a restart.
export IDESK_UPLOAD_TMP="$IDESK_DOWNLOADS_PATH/.incoming"
rm -rf "$IDESK_UPLOAD_TMP"
mkdir -p "$IDESK_UPLOAD_TMP/nginx" "$IDESK_UPLOAD_TMP/php"
chown www-data:www-data "$IDESK_UPLOAD_TMP" "$IDESK_UPLOAD_TMP/php"
chown nginx:nginx "$IDESK_UPLOAD_TMP/nginx"
chmod 711 "$IDESK_UPLOAD_TMP"
chmod 700 "$IDESK_UPLOAD_TMP/nginx" "$IDESK_UPLOAD_TMP/php"

cat > /usr/local/etc/php/conf.d/zz-idesk-uploads.ini <<EOF
; Written by entrypoint.sh from IDESK_DOWNLOADS_MAX_MB. Edits are lost.
upload_max_filesize = ${IDESK_UPLOAD_BODY_MB}M
post_max_size = ${IDESK_UPLOAD_BODY_MB}M
upload_tmp_dir = ${IDESK_UPLOAD_TMP}/php
EOF

# --- php-fpm pool size ---------------------------------------------------------
# The stock pool is 5 workers. Every heartbeat, sysinfo upload and console page
# needs one, so a few hundred devices fill it, requests queue up in nginx and
# the console stops answering (issue #93). A worker is roughly 35-40 MB.
# Default: 24 workers, or fewer when the container has a memory limit, so that
# a full pool stays under about half of it. IDESK_FPM_MAX_CHILDREN wins.
_mem_mb=""
for _f in /sys/fs/cgroup/memory.max /sys/fs/cgroup/memory/memory.limit_in_bytes; do
    if [ -r "$_f" ]; then
        _mem_mb="$(awk '$1 ~ /^[0-9]+$/ && $1 < 1099511627776 { printf "%d", $1 / 1048576 }' "$_f")"
        break
    fi
done
_fpm_default=24
if _is_uint "$_mem_mb" && [ "$_mem_mb" -gt 0 ]; then
    _fpm_default=$((_mem_mb / 2 / 40))
    [ "$_fpm_default" -gt 24 ] && _fpm_default=24
    [ "$_fpm_default" -lt 5 ] && _fpm_default=5
fi
_fpm_max="${IDESK_FPM_MAX_CHILDREN:-$_fpm_default}"
if ! _is_uint "$_fpm_max" || [ "$_fpm_max" -lt 1 ]; then
    echo "[idesk] WARNING: IDESK_FPM_MAX_CHILDREN='$_fpm_max' is not a whole number above 0; using $_fpm_default"
    _fpm_max="$_fpm_default"
fi
# Spare workers scale with the pool: 24 gives min 3, start 6, max 12.
_fpm_min_spare=$((_fpm_max / 8)); [ "$_fpm_min_spare" -lt 1 ] && _fpm_min_spare=1
_fpm_max_spare=$((_fpm_max / 2)); [ "$_fpm_max_spare" -lt "$_fpm_min_spare" ] && _fpm_max_spare="$_fpm_min_spare"
_fpm_start=$((_fpm_max / 4))
[ "$_fpm_start" -lt "$_fpm_min_spare" ] && _fpm_start="$_fpm_min_spare"
[ "$_fpm_start" -gt "$_fpm_max_spare" ] && _fpm_start="$_fpm_max_spare"
# The file sorts after www.conf and docker.conf, so these values win. The only
# later file, zz-docker.conf, sets daemonize and nothing else.
cat > /usr/local/etc/php-fpm.d/zz-idesk-fpm.conf <<EOF
; Written by entrypoint.sh from IDESK_FPM_MAX_CHILDREN and
; IDESK_LOG_LEVEL. Edits are lost.
[global]
; Let workers finish their request on a reload or stop instead of being killed.
process_control_timeout = 10s

[www]
; Only nginx in this container talks to php-fpm. The base image listens on
; every interface, which exposes FastCGI to the rest of the Docker network.
listen = 127.0.0.1:9000
; /dev/null when IDESK_LOG_LEVEL is warning or quieter.
access.log = ${_fpm_access}
pm = dynamic
pm.max_children = ${_fpm_max}
pm.start_servers = ${_fpm_start}
pm.min_spare_servers = ${_fpm_min_spare}
pm.max_spare_servers = ${_fpm_max_spare}
; Recycle workers now and then so a slow leak cannot grow without bound.
pm.max_requests = 1000
EOF

# --- APP_KEY: use the env if provided, else generate once into /data --------
if [ -z "${APP_KEY:-}" ]; then
    if [ ! -f /data/.app_key ]; then
        _new_key="$(php artisan key:generate --show)"
        idesk_write_private /data/.app_key "$_new_key"
        unset _new_key
        chown www-data:www-data /data/.app_key
        chmod 600 /data/.app_key
        echo "[idesk] generated APP_KEY (persisted in the /data volume)"
    fi
    APP_KEY="$(cat /data/.app_key)"
    export APP_KEY
fi

# --- database ----------------------------------------------------------------
if [ "$_external_db" = 0 ]; then
    [ -f "$DB_DATABASE" ] || su-exec www-data touch "$DB_DATABASE"
fi

# Wait for an external database to accept connections (MySQL etc.).
tries=0
until idesk_db_artisan migrate --force --no-interaction 2>/tmp/migrate.err; do
    tries=$((tries + 1))
    if [ "$tries" -ge 30 ]; then
        echo "[idesk] database not reachable after 150s:" >&2
        cat /tmp/migrate.err >&2
        exit 1
    fi
    echo "[idesk] waiting for database... ($tries)"
    sleep 5
done

# The restore runs as www-data and may need to replace local relay files.
if [ "$RELAY_EMBEDDED" = 1 ]; then
    [ ! -L /data/relay-local ] || idesk_error 'Mount /data/relay-local directly instead of using a symlink.'
    mkdir -p /data/relay-local
    chmod 700 /data/relay-local
    chown www-data:www-data /data/relay-local
    # A copied volume can arrive owned by root. Never follow links or
    # change permissions on a file also reachable from another directory.
    for _name in .bootstrap.lock node_token instance_uid node_snapshot.json blacklist.txt blocklist.txt; do
        _file="/data/relay-local/$_name"
        [ ! -L "$_file" ] || idesk_error 'Unexpected symlink in /data/relay-local.'
        [ -e "$_file" ] || continue
        [ -f "$_file" ] && [ "$(stat -c %h "$_file")" = 1 ] || idesk_error 'Expected a private local relay file.'
        chmod 600 "$_file"
        chown www-data:www-data "$_file"
    done
fi

# Only the committed database row selects a restore batch. Complete the
# swaps before starting either daemon or caching the advertised public key.
if [ "$EMBEDDED" = 1 ]; then
    _mode="$(IDESK_AS_ROOT=0 IDESK_RESTORE_AT_BOOT=1 php artisan idesk:apply-server-restore --print-policy-mode --no-interaction)" ||
        idesk_error 'Could not apply the server restore or read the device approval mode. Check the application log.'
    case "$_mode" in
        approved) export IDESK_POLICY_FAIL_CLOSED=Y ;;
        open) ;;
        *) idesk_error 'Unknown device approval mode. Check the console database.' ;;
    esac
    IDESK_PUBLIC_KEY="$(tr -d ' \r\n' < "$RD_DIR/id_ed25519.pub")"
    export IDESK_PUBLIC_KEY
    idesk_check_server_config "$RD_DIR"
fi

# First boot: create the admin account (no-op once any user exists).
idesk_db_artisan db:seed --class=Database\\Seeders\\DockerSeeder --force --no-interaction

if [ "$_external_db" = 1 ]; then
    _bound_id="$(php artisan idesk:inspect-console-database --initialize-id --no-interaction)" ||
        idesk_error 'Could not bind the external console database to the data volume.'
    idesk_check_id "$_bound_id"
    [ -z "$_console_id" ] || [ "$_console_id" = "$_bound_id" ] ||
        idesk_error 'External console database changed during startup.'
    _console_id=$_bound_id
fi

# Run the migration for every deployment. The local relay needs a valid
# snapshot before either nginx or PHP is accepting HTTP requests.
_deployment="$(su-exec www-data php artisan idesk:bootstrap-relay-nodes --print-deployment --no-interaction)" ||
    idesk_error 'Relay bootstrap failed. Check the database, deployment settings and volume permissions.'
if [ "$EMBEDDED" = 1 ]; then
    case "$_deployment" in
        managed:*) export IDESK_MANAGED_POOL=1 ;;
        legacy:*) export IDESK_MANAGED_POOL=0 ;;
        *) idesk_error 'Unexpected relay bootstrap result.' ;;
    esac
    cp /etc/idesk/idesk-hbbs.conf /etc/supervisor.d/
fi
if [ "$RELAY_EMBEDDED" = 1 ]; then
    export IDESK_LOCAL_RELAY_UID="${_deployment#*:}"
    su-exec www-data /bin/sh /app/docker/relay-local.sh check ||
        idesk_error 'Embedded relay configuration refused. Check /data/relay-local and the node settings.'
    cp /etc/idesk/idesk-hbbr.conf /etc/supervisor.d/
fi

# --- nginx: point the ws bridge at the iDesk server ------------------------
# Per-request DNS for the ws bridge: use the container's own resolver.
NGINX_RESOLVER="${NGINX_RESOLVER:-$(awk '/^nameserver/{print $2; exit}' /etc/resolv.conf)}"
NGINX_RESOLVER="${NGINX_RESOLVER:-127.0.0.11}"
# nginx wants an IPv6 resolver in square brackets and an IPv4 one without them.
# Some platforms hand the container an IPv6-only /etc/resolv.conf (Railway does),
# and passing that through verbatim aborts startup with
#   nginx: [emerg] invalid port in resolver "fd12::10"
case "$NGINX_RESOLVER" in
    \[*\]) ;;                                  # already bracketed
    *:*)   NGINX_RESOLVER="[$NGINX_RESOLVER]" ;; # bare IPv6 — only v6 has colons
esac
export NGINX_RESOLVER

# Connections per nginx worker. A proxied request holds two descriptors (client
# and php-fpm or the ws upstream), so each worker may open twice as many files,
# capped at what the container allows.
_ngx_conn="${IDESK_NGINX_WORKER_CONNECTIONS:-4096}"
if ! _is_uint "$_ngx_conn" || [ "$_ngx_conn" -lt 64 ]; then
    echo "[idesk] WARNING: IDESK_NGINX_WORKER_CONNECTIONS='$_ngx_conn' is not a whole number of at least 64; using 4096"
    _ngx_conn=4096
fi
_ngx_files=$((_ngx_conn * 2))
if _is_uint "$_fd_hard" && [ "$_ngx_files" -gt "$_fd_hard" ]; then
    _ngx_files="$_fd_hard"
    if [ "$_ngx_conn" -gt "$_ngx_files" ]; then
        echo "[idesk] WARNING: $_ngx_conn nginx connections need more open files than the hard limit ($_fd_hard); using $_ngx_files"
        _ngx_conn="$_ngx_files"
    fi
fi
export NGINX_WORKER_CONNECTIONS="$_ngx_conn" NGINX_WORKER_RLIMIT_NOFILE="$_ngx_files"

envsubst '${IDESK_WS_HOST} ${IDESK_HBBS_WS_PORT} ${IDESK_RELAY_WS_ROUTE} ${NGINX_RESOLVER} ${IDESK_UPLOAD_BODY_MB} ${IDESK_UPLOAD_TMP} ${IDESK_DOWNLOADS_PATH} ${IDESK_HTTP_PORT} ${NGINX_WORKER_CONNECTIONS} ${NGINX_WORKER_RLIMIT_NOFILE}' < /etc/nginx/nginx.conf.template > /etc/nginx/nginx.conf
nginx -t -q

php artisan config:cache --no-interaction -q
php artisan route:cache --no-interaction -q
php artisan view:cache --no-interaction -q

# Hand storage back to www-data: the caches above were built as root, and a
# root `docker exec` before 1.14 could leave cache folders php-fpm cannot write.
chown -R www-data:www-data /app/storage /app/bootstrap/cache
unset IDESK_AS_ROOT CORTENDESK_AS_ROOT

if [ "$EMBEDDED" = 1 ]; then
    echo "[idesk] ready — console on :$IDESK_HTTP_PORT, ID server on :$IDESK_HBBS_PORT"
    if [ "$RELAY_EMBEDDED" = 1 ]; then echo "[idesk] local relay on :$IDESK_HBBR_PORT"; fi
    echo "[idesk] server ${IDESK_SERVER_VERSION:-?}, key ${IDESK_PUBLIC_KEY}"
else
    echo "[idesk] ready — listening on :$IDESK_HTTP_PORT (ws bridge -> ${IDESK_WS_HOST}:$IDESK_HBBS_WS_PORT/$IDESK_HBBR_WS_PORT)"
fi
echo "[idesk] php-fpm ${_fpm_max} workers, nginx ${NGINX_WORKER_CONNECTIONS} connections per worker, ${FD_LIMIT} open files"
if [ "$EMBEDDED" = 1 ] && [ "$_initial_peers" = 1 ]; then
    idesk_finish_first_boot &
else
    if [ "$EMBEDDED" = 1 ] && [ "$_peer_state" != ready ]; then
        [ -s "$_peers" ] && [ "$(idesk_peer_state "$_peers")" = ready ] ||
            idesk_error 'The peer database is missing or invalid after restore.'
    fi
    idesk_finish_install
fi
exec supervisord -c /etc/supervisord.conf
