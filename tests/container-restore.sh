#!/usr/bin/env bash
# The runner builds this image locally. Use only its own anonymous /data
# volume, no published ports, no external servers and no deployment secrets.
set -euo pipefail
export IDESK_ADMIN_PASSWORD
IDESK_ADMIN_PASSWORD=$(openssl rand -hex 24)
container=$(docker run -d --network none -e IDESK_ADMIN_PASSWORD idesk-local:restore-test)
unset IDESK_ADMIN_PASSWORD
trap 'docker rm -fv "$container" >/dev/null' EXIT

wait_ready() {
    for _ in {1..40}; do
        if [[ $(docker inspect -f '{{.State.Running}}' "$container") != true ]]; then
            docker logs --tail 40 "$container"
            return 1
        fi
        if docker exec "$container" curl -fs --noproxy '*' --max-time 4 \
            -o /dev/null http://127.0.0.1:8080/health/ready; then
            docker exec "$container" test -s /data/idesk-server/db_v2.sqlite3 && return 0
        fi
        sleep 3
    done
    echo "Readiness timed out" >&2
    return 1
}

wait_ready
before=$(docker exec "$container" cat /data/idesk-server/id_ed25519.pub)
[[ -n "$before" ]]
docker exec -i -u www-data "$container" php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$service = app(App\Services\Backups\BackupService::class);
$backup = $service->create();
$result = $service->restore($backup['path']);
if (! $result['restart_needed'] || ! in_array('db_v2.sqlite3', $result['files'], true)) {
    throw new RuntimeException('Server state was not staged.');
}
PHP
docker restart "$container" >/dev/null
wait_ready
[[ "$before" == "$(docker exec "$container" cat /data/idesk-server/id_ed25519.pub)" ]]
docker exec -u www-data "$container" php -r '
    $db = new PDO("sqlite:/data/idesk.sqlite");
    if ($db->query("SELECT COUNT(*) FROM pending_server_restores")->fetchColumn() != 0
        || $db->query("SELECT COUNT(*) FROM users WHERE browser_session_version IS NOT NULL")->fetchColumn() != 1
        || glob("/data/idesk-server/.idesk-restore-*") !== []
        || file_exists("/data/.idesk-initializing")) {
        throw new RuntimeException("Incomplete restore or initialization.");
    }'
echo "Container ready after restore with the same public identity."
