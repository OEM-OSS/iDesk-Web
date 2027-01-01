#!/usr/bin/env bash
# Sourced by container-restore.sh. All fixtures use the exact CI image,
# private volumes, loopback and no published ports or deployment secrets.

wait_registered() {
    for _ in {1..35}; do
        if docker exec -u www-data "$container" php -r '
            $db = new PDO("sqlite:/data/idesk.sqlite");
            $q = $db->prepare("SELECT count(*) FROM relay_nodes n
                JOIN relay_node_credentials c ON c.relay_node_id = n.id
                WHERE n.kind = ? AND n.config_version = n.applied_version
                  AND n.server_version IS NOT NULL AND n.last_sync_at IS NOT NULL
                  AND c.last_used_at IS NOT NULL AND c.instance_uid IS NOT NULL");
            $q->execute([$argv[1]]);
            if ((int) $q->fetchColumn() !== 1) exit(1);
            require "vendor/autoload.php";
            $app = require "bootstrap/app.php";
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $node = App\Models\RelayNode::with("credential")->where("kind", $argv[1])->sole();
            $sample = app(App\Services\RelayRuntime::class)->status($node);
            // A pinned 3.1 hbbr never negotiates heartbeats. On 3.2 the CLI
            // must see the sample written by FPM for this particular boot.
            if (! $node->credential->boot_id) exit($sample["heartbeat"] === "unsupported" ? 0 : 1);
            exit($sample["heartbeat"] === "fresh" && $sample["applied_version"] === $node->config_version ? 0 : 1);
        ' "$1"; then return 0; fi
        sleep 2
    done
    echo "Timed out waiting for $1 registration, version acknowledgement and negotiated heartbeat." >&2
    return 1
}

wait_route() {
    for _ in {1..30}; do
        if [[ $(docker exec -u www-data "$container" php -r '
            require "vendor/autoload.php";
            $app = require "bootstrap/app.php";
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (in_array($argv[1], app(App\Services\AdvertisedRelays::class)->live() ?? [], true)) echo "published";
        ' "$1") == published ]]; then return 0; fi
        sleep 2
    done
    echo 'The ID server did not publish the confirmed relay.' >&2
    return 1
}

check_required_tickets() {
    docker exec -u www-data "$1" php -r '
        $snapshot = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
        exit(($snapshot["config"]["relay_ticket_mode"] ?? null) === "required" ? 0 : 1);
    ' "$2/node_snapshot.json"
    echo "Required relay tickets verified in $2."
}

check_local_relay() {
    check_required_tickets "$container" /data/relay-local
    docker exec -u www-data "$container" sh -ec '
        test "$(stat -c %U:%G:%a /app/storage/framework/relay_runtime)" = www-data:www-data:700
        cd /data/relay-local
        test "$(stat -c %U:%G:%a .)" = www-data:www-data:700
        for file in node_token instance_uid node_snapshot.json .bootstrap.lock; do
            test -s "$file" || test "$file" = .bootstrap.lock
            test "$(stat -c %U:%G:%a "$file")" = www-data:www-data:600
        done
        test ! -e id_ed25519
        test ! -e db_v2.sqlite3
        test ! -e .env
        for name in /proc/[0-9]*/comm; do
            [ "$(cat "$name" 2>/dev/null || :)" = idesk-hbbr ] || continue
            base=${name%/comm}
            test "$(readlink "$base/cwd")" = /data/relay-local
            tr "\000" "\n" < "$base/environ" | grep -qx "IDESK_NODE_TOKEN_FILE=/data/relay-local/node_token"
            tr "\000" "\n" < "$base/environ" | grep -qx "IDESK_RELAY_REJECT_ANONYMOUS=true"
            if tr "\000" "\n" < "$base/environ" | grep -Eq "^(KEY|IDESK_NODE_TOKEN|(IDESK|CORTENDESK)_(SERVER_SECRET|PRIVATE_KEY_FILE)|APP_KEY|DB_[A-Z_]+)="; then
                echo "The local relay inherited private environment data." >&2
                exit 1
            fi
            exit 0
        done
        exit 1
    '
    # Prove the Rust reader accepted the PHP snapshot before registration.
    docker logs "$container" 2>&1 | grep -F 'Relay node: restored configuration version' >/dev/null
}

check_id_only_and_remote() (
    local credentials relay='' container=''
    credentials=$(docker volume create)
    trap '
        if [[ -n $relay ]]; then docker rm -fv "$relay" >/dev/null; fi
        if [[ -n $container ]]; then docker rm -fv "$container" >/dev/null; fi
        docker volume rm "$credentials" >/dev/null
    ' EXIT
    export IDESK_ADMIN_PASSWORD
    IDESK_ADMIN_PASSWORD=$(openssl rand -hex 24)
    container=$(docker run -d --network none -e IDESK_ADMIN_PASSWORD \
        -e IDESK_EMBEDDED_HBBS=true -e IDESK_EMBEDDED_HBBR=false \
        -v "$credentials:/run/fixture" idesk-local:restore-test)
    unset IDESK_ADMIN_PASSWORD
    wait_ready
    docker exec "$container" curl -fsS --noproxy '*' http://127.0.0.1:8080/health/ready |
        jq -e '.ready == true and .relay_pool.enabled == 0 and .relay_pool.available == false' >/dev/null
    check_bridges /ws/id
    [[ $(docker exec "$container" curl -sS --noproxy '*' -o /dev/null -w '%{http_code}' \
        http://127.0.0.1:8080/ws/relay) == 503 ]]
    docker exec "$container" sh -ec '
        test ! -e /etc/supervisor.d/idesk-hbbr.conf
        test ! -e /data/relay-local
        chown www-data:www-data /run/fixture
        chmod 700 /run/fixture
    '
    laravel_check 'Standalone relay provisioned.' <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach ([21117, 21119] as $port) {
    if (@stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 1)) {
        throw new RuntimeException('Unexpected local relay listener.');
    }
}
if (config('idesk.embedded_hbbr') || ! config('idesk.embedded_hbbs')
    || config('idesk.relay_server') || app(App\Services\RelayPool::class)->published()['nodes']) {
    throw new RuntimeException('Unexpected relay on the empty ID-only installation.');
}
[$node, $token] = app(App\Services\RelayNodeManager::class)->create([
    'name' => 'Remote test node', 'advertise_host' => '127.0.0.1', 'advertise_port' => 24117,
    'listen_host' => '0.0.0.0', 'listen_port' => 24117,
]);
umask(0077);
file_put_contents('/run/fixture/uid', $node->node_uid);
file_put_contents('/run/fixture/node_token', $token);
echo "Standalone relay provisioned.\n";
PHP
    # Only the fixture token and network namespace are shared. Give the
    # second container a separate data volume and no ID or Web credentials.
    relay=$(docker run -d --network "container:$container" \
        -v "$credentials:/run/fixture:ro" --entrypoint /bin/sh idesk-local:restore-test -ec '
            umask 077
            mkdir /data/relay
            chown www-data:www-data /data/relay
            cd /data/relay
            exec su-exec www-data env -i IDESK_NODE_URL=http://127.0.0.1:8080 \
                IDESK_NODE_UID="$(cat /run/fixture/uid)" \
                IDESK_NODE_TOKEN_FILE=/run/fixture/node_token IDESK_NODE_DATA_DIR=/data/relay \
                /usr/bin/idesk-hbbr -p 24117
        ')
    wait_registered managed
    wait_route 127.0.0.1:24117
    docker exec "$relay" sh -ec 'test -s /data/relay/node_snapshot.json && test ! -e /data/idesk-server'
    check_required_tickets "$relay" /data/relay
    laravel_check 'Limits updated.' <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$node = App\Models\RelayNode::where('kind', 'managed')->sole();
app(App\Services\RelayNodeManager::class)->update($node, ['limits' => ['total' => 512]]);
echo "Limits updated.\n";
PHP
    wait_registered managed
    check_required_tickets "$relay" /data/relay
    docker exec "$relay" php -r '
        $snapshot = json_decode(file_get_contents("/data/relay/node_snapshot.json"), true);
        exit(($snapshot["config"]["limits"]["total"] ?? null) === 512 ? 0 : 1);
    '
    echo 'Web + ID, standalone registration, probe, routing and live updates verified.'
)

check_external_bridges() (
    local container
    export IDESK_ADMIN_PASSWORD
    IDESK_ADMIN_PASSWORD=$(openssl rand -hex 24)
    container=$(docker run -d --network none -e IDESK_ADMIN_PASSWORD \
        -e CORTENDESK_EMBEDDED_SERVER=false -e IDESK_ID_SERVER=external.invalid:22116 -e IDESK_WS_HOST=127.0.0.1 \
        -e IDESK_HBBS_PORT=22116 -e IDESK_HBBR_PORT=23117 idesk-local:restore-test)
    trap 'docker rm -fv "$container" >/dev/null' EXIT
    unset IDESK_ADMIN_PASSWORD
    for _ in {1..40}; do
        if docker exec "$container" curl -fs --noproxy '*' -o /dev/null http://127.0.0.1:8080/health/live; then break; fi
        sleep 2
    done
    docker exec "$container" sh -ec '
        test ! -e /data/idesk-server
        test ! -e /data/relay-local
        test ! -e /etc/supervisor.d/idesk-hbbs.conf
        test ! -e /etc/supervisor.d/idesk-hbbr.conf
    '
    # Mock two upstreams in this isolated network and check the Upgrade
    # headers actually forwarded by nginx on the configured external ports.
    docker exec -d -u www-data "$container" php -r '
        $servers = [stream_socket_server("tcp://127.0.0.1:22118"), stream_socket_server("tcp://127.0.0.1:23119")];
        touch("/tmp/bridges-ready");
        foreach ($servers as $server) {
            $c = stream_socket_accept($server, 12);
            if (! $c) exit(1);
            stream_set_timeout($c, 5);
            $headers = "";
            while (($line = fgets($c)) !== false && trim($line) !== "") $headers .= strtolower($line);
            if (! str_contains($headers, "upgrade: websocket") || ! str_contains($headers, "connection: upgrade")) exit(1);
            fwrite($c, "HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: websocket\r\n\r\n");
            fclose($c);
        }
    '
    for _ in {1..10}; do
        if docker exec "$container" test -e /tmp/bridges-ready; then break; fi
        sleep 1
    done
    check_bridges
    echo 'Legacy external ID and relay WebSocket bridges verified.'
)

check_unsupported_role() (
    local container
    container=$(docker run -d --network none -e IDESK_EMBEDDED_HBBS=false \
        -e IDESK_EMBEDDED_HBBR=true idesk-local:restore-test)
    trap 'docker rm -fv "$container" >/dev/null' EXIT
    [[ "$(timeout 30s docker wait "$container")" == 1 ]]
    docker logs "$container" 2>&1 | grep -F 'IDESK_EMBEDDED_HBBR requires IDESK_EMBEDDED_HBBS' >/dev/null
)
