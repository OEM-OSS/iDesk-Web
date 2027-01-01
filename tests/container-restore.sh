#!/usr/bin/env bash
# The runner builds this image locally. Use only its own anonymous /data
# volume, no published ports, no external servers and no deployment secrets.
set -euo pipefail
export IDESK_ADMIN_PASSWORD
IDESK_ADMIN_PASSWORD=$(openssl rand -hex 24)
container=$(docker run -d --network none -e IDESK_ADMIN_PASSWORD -e IDESK_RELAY_REJECT_ANONYMOUS=true idesk-local:restore-test)
unset IDESK_ADMIN_PASSWORD
trap 'docker rm -fv "$container" >/dev/null' EXIT

wait_ready() {
    for _ in {1..40}; do
        if [[ $(docker inspect -f '{{.State.Running}}' "$container") != true ]]; then
            docker logs --tail 40 "$container"
            return 1
        fi
        if docker exec "$container" curl -fs --noproxy '*' --max-time 4 \
            -w '\n%{http_code}' http://127.0.0.1:8080/health/ready |
            jq -es 'length == 2 and .[1] == 200 and .[0].ready == true' >/dev/null; then
            docker exec "$container" sh -ec 'test -s /data/idesk-server/db_v2.sqlite3 && test -f /data/.idesk-installed && test ! -e /data/.idesk-initializing' && return 0
        fi
        sleep 3
    done
    echo "Readiness timed out" >&2
    return 1
}

# Laravel's CLI exception handler can print an error and return status 0
# when PHP reads a script from stdin. Require proof it reached the last line.
laravel_check() {
    local output
    output=$(docker exec -i -u www-data "$container" php) || {
        printf '%s\n' "$output" >&2
        return 1
    }
    printf '%s\n' "$output"
    [[ "${output##*$'\n'}" == "$1" ]]
}

check_headers() {
    local path=$1 frame=$2 referrer=$3 ancestors=$4 headers expected
    headers=$(docker exec "$container" curl -fsS --noproxy '*' --max-time 8 \
        -D - -o /dev/null "http://127.0.0.1:8080/$path" | tr -d '\r')
    grep -Eq '^HTTP/[^ ]+ 200 ' <<<"$headers"
    if grep -Eiq '^Server: nginx/' <<<"$headers"; then
        echo "nginx version is visible on /$path" >&2
        return 1
    fi
    for expected in "X-Frame-Options: $frame" "X-Content-Type-Options: nosniff" \
        "Referrer-Policy: $referrer" \
        "Permissions-Policy: accelerometer=(), bluetooth=(), camera=(), geolocation=(), gyroscope=(), hid=(), magnetometer=(), midi=(), payment=(), serial=(), usb=()" \
        "X-Robots-Tag: noindex, nofollow" \
        "Content-Security-Policy: frame-ancestors '$ancestors'; object-src 'none'; base-uri 'self'"; do
        if [[ $(grep -Ficx "$expected" <<<"$headers") != 1 ]]; then
            echo "Unexpected header for /$path. Expected one $expected" >&2
            return 1
        fi
    done
}

check_sqlite_owner() {
    docker exec -u www-data "$container" sh -ec '
        uid=$(id -u)
        test -s /data/idesk.sqlite
        test "$(stat -c %u /data/idesk.sqlite)" = "$uid"
        test -w /data/idesk.sqlite
        for file in /data/idesk.sqlite-journal /data/idesk.sqlite-wal /data/idesk.sqlite-shm; do
            [ -e "$file" ] || continue
            # A checkpoint may remove a sidecar between checks.
            if ! owner=$(stat -c %u "$file" 2>/dev/null) || ! test -w "$file"; then
                [ ! -e "$file" ] && continue
                exit 1
            fi
            test "$owner" = "$uid"
        done
    '
    echo "SQLite and active sidecars are writable by www-data."
}

check_startup_modes() {
    # PID 1 is supervisord, which passes both startup modes to the ID server.
    docker exec "$container" sh -ec '
        tr "\000" "\n" </proc/1/environ | grep -qx "IDESK_POLICY_FAIL_CLOSED=Y"
        tr "\000" "\n" </proc/1/environ | grep -qx "IDESK_REGISTER_AUTH_BOOT=strict"
    '
    echo "Approved access and strict registration verified at startup."
}

wait_ready
check_startup_modes
check_sqlite_owner
if [[ -n ${EXPECTED_SERVER_REF:-} ]]; then
    test "$(docker exec "$container" printenv IDESK_SERVER_REF)" = "$EXPECTED_SERVER_REF"
    test "$(docker exec "$container" printenv IDESK_SERVER_VERSION)" = "${EXPECTED_SERVER_REF%@*}"
fi
if [[ -n ${GITHUB_SHA:-} ]]; then
    test "$(docker exec "$container" printenv IDESK_BUILD_SHA)" = "$GITHUB_SHA"
    if [[ ${GITHUB_REF:-} == refs/heads/test ]]; then
        test "$(docker exec "$container" printenv IDESK_BUILD_CHANNEL)" = test
        test "$(docker exec "$container" printenv IDESK_BUILD_VERSION)" = "test-${GITHUB_SHA:0:12}"
    fi
fi
forbidden='github\.com/|OEM-OSS|CortenDesk|AGPL-3\.0|idesk-license\.txt|Laravel|LEGAL\.txt'
for page in login s; do
    html=$(docker exec "$container" curl -fsS --noproxy '*' --max-time 8 "http://127.0.0.1:8080/$page")
    if grep -Eiq "$forbidden" <<<"$html"; then
        echo "Unexpected repository or license reference in /$page" >&2
        exit 1
    fi
done
for path in up idesk-license.txt assets/fonts/figtree/OFL.txt assets/vendor/{apexcharts,bootstrap,remixicon}/LICENSE; do
    status=$(docker exec "$container" curl -sS --noproxy '*' --max-time 8 -o /dev/null -w '%{http_code}' "http://127.0.0.1:8080/$path")
    [[ $status == 404 ]] || { echo "Unexpected HTTP $status for /$path" >&2; exit 1; }
done
docker exec "$container" sh -ec '
    test -z "$(find /app/public -type f \( -iname LICENSE -o -iname NOTICE -o -iname OFL.txt -o -iname "*.LEGAL.txt" \) -print -quit)"
    find /app/public/assets /app/public/rdclient -type f \( -name "*.css" -o -name "*.js" -o -name "*.svg" \) |
        while IFS= read -r file; do
            if grep -Eiq "$1" "$file"; then echo "Unexpected reference in $file" >&2; exit 1; fi
        done
' sh "$forbidden"
echo "Web build identity and public pages verified"
check_headers login SAMEORIGIN same-origin self
check_headers rdclient/app.js SAMEORIGIN same-origin self
check_headers s DENY no-referrer none
docker exec "$container" sh -ec 'test -z "$(find /app/public/rdclient -name "*.map" -print -quit)"'
echo "Console, share page, static headers and production assets verified."
check_bridges() {
    docker exec -i -u www-data -e "BRIDGES=${*:-/ws/id /ws/relay}" "$container" php <<'PHP'
<?php
foreach (explode(' ', getenv('BRIDGES')) as $path) {
    $socket = stream_socket_client('tcp://127.0.0.1:8080', $errno, $error, 4);
    if (! $socket) {
        throw new RuntimeException("Cannot connect to the local bridge for {$path}.");
    }
    stream_set_timeout($socket, 4);
    $key = base64_encode(random_bytes(16));
    fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: Upgrade\r\n"
        ."Upgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: {$key}\r\n\r\n");
    $status = fgets($socket);
    fclose($socket);
    if (! is_string($status) || ! str_starts_with($status, 'HTTP/1.1 101 ')) {
        throw new RuntimeException("WebSocket upgrade failed on {$path}.");
    }
}
echo "ID and relay WebSocket upgrades passed.\n";
PHP
}
source tests/container-relay.sh
wait_registered embedded
check_local_relay
check_bridges
# Explicit new zero values take precedence over legacy flags, even for
# commands that run before the Laravel environment is loaded.
check_artisan_user() {
    docker exec -u root -e "EXPECTED_USER=$1" -e "IDESK_DOCKER=$2" -e CORTENDESK_DOCKER=1 \
        -e IDESK_AS_ROOT=0 -e CORTENDESK_AS_ROOT=1 "$container" php -r '
        register_shutdown_function(static function () {
            if (posix_geteuid() !== posix_getpwnam(getenv("EXPECTED_USER"))["uid"]) {
                fwrite(STDERR, "Unexpected artisan privileges.\n");
                exit(1);
            }
        });
        require "/app/artisan";
    ' -- --version
}
check_artisan_user www-data 1
check_artisan_user root 0
before=$(docker exec "$container" cat /data/idesk-server/id_ed25519.pub)
[[ -n "$before" ]]

# Construct an old SQLite fixture in the anonymous volume while the daemons
# are stopped. Include the relay tables to exercise adoption on upgrade.
docker stop "$container" >/dev/null
fixture_files() {
    docker run --rm --network none --volumes-from "$container" -u www-data \
        --entrypoint /bin/sh idesk-local:restore-test -ec "cd /data/idesk-server && $1"
}
fixture_files 'mv db_v2.sqlite3 db_v2.sqlite3.saved'
for peer_state in missing empty unrelated; do
    expected='Missing or empty peer database'
    if [[ $peer_state == empty ]]; then fixture_files 'touch db_v2.sqlite3'; fi
    if [[ $peer_state == unrelated ]]; then
        fixture_files 'cp /data/idesk.sqlite db_v2.sqlite3'
        expected='Invalid peer database schema'
    fi
    (
        probe=$(docker run -d --network none --volumes-from "$container" idesk-local:restore-test)
        trap 'docker rm -f "$probe" >/dev/null' EXIT
        [[ "$(timeout 45s docker wait "$probe")" == 1 ]]
        docker logs "$probe" 2>&1 | grep -F "$expected" >/dev/null
    )
    if [[ $peer_state == unrelated ]]; then
        fixture_files 'cmp /data/idesk.sqlite db_v2.sqlite3'
    else
        fixture_files 'test ! -s db_v2.sqlite3'
    fi
done
fixture_files 'mv -f db_v2.sqlite3.saved db_v2.sqlite3'
echo "An installed volume refused missing, empty and unrelated peer databases."
docker run --rm -i --network none --volumes-from "$container" -u www-data \
    -e DB_DATABASE=/data/idesk.sqlite --entrypoint /bin/sh idesk-local:restore-test -es <<'SH'
export APP_KEY="$(cat /data/.app_key)"
php artisan migrate:rollback --force --step=16 \
    --path=database/migrations/2026_12_22_000001_add_browser_session_version_to_users.php \
    --path=database/migrations/2026_12_22_000002_create_pending_server_restores_table.php \
    --path=database/migrations/2026_12_27_000001_create_relay_nodes_table.php \
    --path=database/migrations/2026_12_27_000002_create_relay_node_credentials_table.php \
    --path=database/migrations/2026_12_27_000003_add_relay_node_id_to_relay_sessions.php \
    --path=database/migrations/2026_12_28_000001_add_relay_health_settings.php \
    --path=database/migrations/2026_12_28_000002_add_account_uid_to_users.php \
    --path=database/migrations/2026_12_28_000003_link_address_books_and_add_capabilities.php \
    --path=database/migrations/2026_12_29_000001_backfill_browser_session_versions.php \
    --path=database/migrations/2026_12_29_000002_fix_implicit_timestamp_updates.php \
    --path=database/migrations/2026_12_29_000003_add_reports_boot_id_to_relay_node_credentials.php \
    --path=database/migrations/2026_12_29_000004_retire_unused_password_resets.php \
    --path=database/migrations/2026_12_30_000001_add_registration_revision_to_relay_node_credentials.php \
    --path=database/migrations/2026_12_31_000001_add_must_change_password_to_users_table.php \
    --path=database/migrations/2027_01_01_000001_protect_client_tokens.php \
    --path=database/migrations/2027_01_01_000002_add_device_credential_revision.php
php <<'PHP'
<?php
$db = new PDO('sqlite:/data/idesk.sqlite');
$db->exec("DELETE FROM settings WHERE key LIKE 'relay_%'");
if ($db->query("SELECT COUNT(*) FROM pragma_table_info('users') WHERE name IN ('browser_session_version','account_uid','must_change_password')")->fetchColumn()
    || $db->query("SELECT COUNT(*) FROM sqlite_schema WHERE name='pending_server_restores'")->fetchColumn()
    || $db->query("SELECT COUNT(*) FROM sqlite_schema WHERE name='relay_nodes'")->fetchColumn()
    || $db->query("SELECT COUNT(*) FROM sqlite_schema WHERE name='device_ticket_revocations'")->fetchColumn()
    || $db->query("SELECT COUNT(*) FROM pragma_table_info('devices') WHERE name='credential_rev'")->fetchColumn()
    || $db->query("SELECT COUNT(*) FROM pragma_table_info('address_book_rules') WHERE name LIKE 'can_%'")->fetchColumn()
    || $db->query("SELECT COUNT(*) FROM pragma_table_info('address_book_entries') WHERE name IN ('device_id','device_linked')")->fetchColumn()
    || $db->exec("UPDATE users SET name='Before upgrade'") !== 1) {
    throw new RuntimeException('Unexpected pre-upgrade fixture.');
}
$insert = $db->prepare("INSERT INTO password_resets (user_id,token_hash,used_at,expires_at)
    SELECT id, ?, ?, datetime('now','+1 hour') FROM users");
$insert->execute([hash('sha256', 'upgrade-unused'), null]);
$insert->execute([hash('sha256', 'upgrade-used'), gmdate('Y-m-d H:i:s')]);
PHP
SH
docker start "$container" >/dev/null
wait_ready
check_sqlite_owner
wait_registered embedded
[[ "$before" == "$(docker exec "$container" cat /data/idesk-server/id_ed25519.pub)" ]]
instance_before=$(docker exec "$container" cat /data/relay-local/instance_uid)
laravel_check 'Restore staged and verified.' <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$service = app(App\Services\Backups\BackupService::class);
// value() sets a limit. Reusing that builder for an SQLite update can
// change its selected columns to rowid and invalidate the next read.
$users = static fn () => Illuminate\Support\Facades\DB::table('users');
if ($users()->value('name') !== 'Before upgrade' || ! $users()->value('browser_session_version') || ! $users()->value('account_uid')
    || ! Illuminate\Support\Facades\Schema::hasColumn('users', 'must_change_password') || (int) $users()->value('must_change_password') !== 0
    || ! Illuminate\Support\Facades\Schema::hasColumns('relay_node_credentials', ['reports_boot_id', 'registration_revision'])
    || ! Illuminate\Support\Facades\Schema::hasColumn('devices', 'credential_rev')
    || ! Illuminate\Support\Facades\Schema::hasTable('device_ticket_revocations')
    || ! Illuminate\Support\Facades\Schema::hasColumns('address_book_rules', ['can_view','can_connect','can_use_credential','can_manage_credential','can_delegate'])
    || ! Illuminate\Support\Facades\Schema::hasColumns('address_book_entries', ['device_id','device_linked'])
    || Illuminate\Support\Facades\DB::table('pending_server_restores')->count() !== 0) {
    throw new RuntimeException('Upgrade did not preserve the account and initialize its identity.');
}
$resets = static fn () => Illuminate\Support\Facades\DB::table('password_resets');
if ($resets()->where('token_hash', hash('sha256', 'upgrade-unused'))->exists()
    || ! $resets()->where('token_hash', hash('sha256', 'upgrade-used'))->whereNotNull('used_at')->exists()) {
    throw new RuntimeException('Upgrade did not retire only unused password resets.');
}
echo "Upgrade retired unused password resets and preserved used records.\n";
echo "SQLite fixture upgraded with the original account and public identity.\n";
$users()->update(['name' => 'Before backup']);
App\Models\Setting::put('server_access_mode', 'approved');
$backup = $service->create();
$archive = new PharData($backup['path']);
if (isset($archive['db/relay_node_credentials.ndjson.gz']) || isset($archive['files/relay-local/node_token'])) {
    throw new RuntimeException('Relay credential in backup.');
}
unset($archive);
$service->verify($backup['path']);
$service->delete($backup['name']);
putenv('IDESK_BACKUP_PASSPHRASE='.bin2hex(random_bytes(32)));
config(['idesk.backup_require_encryption' => true]);
$backup = $service->create();
if (! str_ends_with($backup['name'], '.tar.enc') || ! ($backup['manifest']['encrypted'] ?? false)) {
    throw new RuntimeException('Expected an encrypted archive.');
}
App\Models\Setting::put('server_access_mode', 'open');
$users()->update(['name' => 'After backup']);
if ($users()->value('name') !== 'After backup') {
    throw new RuntimeException('Could not prepare the modified account.');
}
$peer = new PDO('sqlite:/data/idesk-server/db_v2.sqlite3');
$peer->exec('CREATE TABLE after_backup (marker INTEGER)');
$rejected = false;
try {
    $service->restore($backup['path'], bin2hex(random_bytes(32)));
} catch (RuntimeException $e) {
    $rejected = $e->getMessage() === 'Backup authentication failed.';
}
$verified = $service->verify($backup['path']);
if (! $rejected || $verified['rows'] !== array_sum($backup['manifest']['tables'])
    || $users()->value('name') !== 'After backup'
    || Illuminate\Support\Facades\DB::table('pending_server_restores')->exists()) {
    throw new RuntimeException('Failed encrypted backup verification or wrong-key protection.');
}
$result = $service->restore($backup['path']);
if (! $result['restart_needed'] || ! in_array('db_v2.sqlite3', $result['files'], true)) {
    throw new RuntimeException('Restore did not report a staged peer database.');
}
if ($users()->value('name') !== 'Before backup') {
    throw new RuntimeException('The original user was not restored before restart.');
}
if (Illuminate\Support\Facades\DB::table('pending_server_restores')->count() !== 1) {
    throw new RuntimeException('Expected exactly one pending restore.');
}
if ($peer->query('SELECT COUNT(*) FROM after_backup')->fetchColumn() != 0) {
    throw new RuntimeException('The running peer database changed before restart.');
}
echo "Restore staged and verified.\n";
PHP
(
    archive=$(mktemp)
    trap 'rm -f "$archive"' EXIT
    docker exec -u www-data "$container" sh -ec 'set -- /data/backups/*.tar.enc; test "$#" -eq 1; cat "$1"' >"$archive"
    [[ "$(head -c 8 "$archive")" == IDESKBK2 ]]
    if tar -tf "$archive" >/dev/null 2>&1; then
        echo 'Encrypted archive is readable by tar.' >&2
        exit 1
    fi
    if LC_ALL=C grep -aEq 'app_key|id_ed25519|server_secret' "$archive"; then
        echo 'Encrypted archive exposes a sensitive member name.' >&2
        exit 1
    else
        [[ $? == 1 ]]
    fi
    echo 'Encrypted archive, wrong-key rejection and dry run verified.'
)
docker stop "$container" >/dev/null
# Exercise the image's ownership checks on disposable paths only.
docker run --rm --network none -u root --entrypoint /bin/sh idesk-local:restore-test -ec '
    . /app/docker/installation.sh
    cd /tmp
    touch protected
    mkdir -p server/.idesk-restore-check
    ln -s /tmp/protected console.sqlite-wal
    if (idesk_own_private_file console.sqlite-wal); then exit 1; fi
    ln -s /tmp server/.idesk-restore-link
    if (idesk_prepare_server_storage server); then exit 1; fi
    rm server/.idesk-restore-link
    ln protected server/.idesk-restore-check/db_v2.sqlite3
    if (idesk_prepare_server_storage server); then exit 1; fi
    test "$(stat -c %u protected)" = 0
    echo "Rejected linked SQLite sidecar, restore directory and hard-linked peer file."
'
# A committed, complete restore is allowed to replace a missing live file.
fixture_files 'mv db_v2.sqlite3 db_v2.sqlite3.before-restore'
# Simulate a copied volume. The unprivileged restore must be able to
# replace the private relay files before normal bootstrap runs.
docker run --rm --network none --volumes-from "$container" -u root \
    --entrypoint /bin/sh idesk-local:restore-test -ec '
        chown root:root /data/idesk.sqlite
        chmod 600 /data/idesk.sqlite
        chown -R root:root /data/idesk-server
        set -- /data/idesk-server/.idesk-restore-*
        test "$#" = 1
        test -d "$1"
        test -s "$1/db_v2.sqlite3"
        test "$(stat -c %u:%a /data/idesk.sqlite)" = 0:600
        test "$(stat -c %u:%a "$1")" = 0:700
        test "$(stat -c %u:%a "$1/db_v2.sqlite3")" = 0:600
        echo "Copied root-owned SQLite (0600) and committed restore directory (0700)."
        cd /data/relay-local
        chown root:root . .bootstrap.lock node_token instance_uid node_snapshot.json
        chmod 700 .
    '
docker start "$container" >/dev/null
wait_ready
check_sqlite_owner
docker exec -u www-data "$container" sh -ec '
    test "$(stat -c %a /data/idesk.sqlite)" = 600
    test "$(stat -c %u /data/idesk-server)" = "$(id -u)"
    test -w /data/idesk-server/db_v2.sqlite3
'
wait_registered embedded
check_local_relay
[[ "$instance_before" != "$(docker exec "$container" cat /data/relay-local/instance_uid)" ]]
check_bridges
[[ "$before" == "$(docker exec "$container" cat /data/idesk-server/id_ed25519.pub)" ]]
check_startup_modes
docker exec -i -u www-data "$container" php <<'PHP'
<?php
    $db = new PDO("sqlite:/data/idesk.sqlite");
    $peer = new PDO("sqlite:/data/idesk-server/db_v2.sqlite3");
    if ($db->query("SELECT COUNT(*) FROM pending_server_restores")->fetchColumn() != 0
        || $db->query("SELECT value FROM settings WHERE key='server_access_mode'")->fetchColumn() !== 'approved'
        || $db->query("SELECT COUNT(*) FROM users WHERE browser_session_version IS NOT NULL AND account_uid IS NOT NULL AND must_change_password=0 AND name='Before backup'")->fetchColumn() != 1
        || $peer->query("SELECT COUNT(*) FROM sqlite_schema WHERE name='after_backup'")->fetchColumn() != 0
        || $peer->query("SELECT COUNT(*) FROM sqlite_schema WHERE type='table' AND name='peer'")->fetchColumn() != 1
        || glob("/data/idesk-server/.idesk-restore-*") !== []
        || file_exists("/data/.idesk-initializing")) {
        throw new RuntimeException("Incomplete restore or initialization.");
    }
PHP
echo "Container ready after restore with the same public identity."

# Exercise the same image with non-adjacent ID and relay ports. Reuse neither
# the database nor the server settings of the restore test.
(
    export IDESK_ADMIN_PASSWORD
    IDESK_ADMIN_PASSWORD=$(openssl rand -hex 24)
    container=$(docker run -d --network none -e IDESK_ADMIN_PASSWORD \
        -e APP_URL=http://127.0.0.1:8080 -e IDESK_HBBS_PORT=22116 -e IDESK_HBBR_PORT=23117 \
        idesk-local:restore-test)
    trap 'docker rm -fv "$container" >/dev/null' EXIT
    unset IDESK_ADMIN_PASSWORD
    wait_ready
    wait_registered embedded
    wait_route 127.0.0.1:23117
    check_bridges
    laravel_check 'Custom ports verified.' <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('idesk.id_server') !== '127.0.0.1:22116'
    || config('idesk.relay_server') !== '127.0.0.1:23117'
    || ! in_array('127.0.0.1:23117', app(App\Services\AdvertisedRelays::class)->live() ?? [], true)
    || ! str_contains((string) app(App\Contracts\RelayConsole::class)->command('sb'), 'Mb/s')) {
    throw new RuntimeException('Custom ID or relay port did not reach the running services.');
}
echo "Custom ports verified.\n";
PHP
    echo "Custom ports, readiness, console commands, relay announcement and both WebSocket bridges verified."
)

check_id_only_and_remote
check_external_bridges
check_unsupported_role
