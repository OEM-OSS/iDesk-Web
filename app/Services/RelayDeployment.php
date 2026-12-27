<?php

namespace App\Services;

use App\Models\RelayNode;
use Illuminate\Support\Str;

final class RelayDeployment
{
    /** The command is reusable. It must never contain a credential, even on the issue response. */
    public function command(RelayNode $node): ?string
    {
        return $this->templates($node)['bash'] ?? null;
    }

    /** @return array{bash:string,compose:string,panel:string,token:string}|null */
    public function templates(RelayNode $node): ?array
    {
        $url = rtrim((string) config('app.url'), '/');
        $ref = (string) config('idesk.server_ref');
        $listen = $node->listen_host ?: '0.0.0.0';
        $port = (int) $node->listen_port;
        $public = (int) $node->advertise_port;
        if ($node->kind !== 'managed' || ! Str::isUuid($node->node_uid)
            || ! RelayNodeValidation::validUrl($url, 'https') || str_contains($url, '?')
            || strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.')) === 'localhost'
            || ! preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,127}(?:@sha256:[a-f0-9]{64})?$/D', $ref)
            || ! filter_var($listen, FILTER_VALIDATE_IP)
            || $port < 1 || $port > 65533 || $public < 1 || $public > 65535) {
            return null;
        }

        $ports = ['"'.$public.':'.$port.'"'];
        if ($node->native_ws_enabled && filter_var($node->advertise_host, FILTER_VALIDATE_IP)) {
            if ($public > 65533) {
                return null;
            }
            $ports[] = '"'.($public + 2).':'.($port + 2).'"';
        } elseif ($node->ws_url || $node->native_ws_enabled) {
            // Terminate TLS at a reverse proxy on this host, outside the relay container.
            $proxyPort = $public === $port + 2 ? $port : $port + 2;
            $ports[] = '"127.0.0.1:'.$proxyPort.':'.($port + 2).'"';
        }

        $uid = strtolower($node->node_uid);
        $directory = '/opt/idesk/relay-'.$uid;
        // The quoted heredocs suppress shell expansion. Compose still interprets '$' in YAML.
        $service = <<<'YAML'
name: idesk-__UID__
services:
  relay:
    image: oemoss/idesk-server:__REF__
    command: ["idesk-hbbr", "-b", "__LISTEN__", "-p", "__PORT__"]
    environment:
      IDESK_NODE_URL: __URL__
      IDESK_NODE_UID: "__UID__"
      IDESK_NODE_TOKEN_FILE: /run/idesk/node_token
      IDESK_NODE_DATA_DIR: /root/relay
    volumes:
      - __DATA__:/root
      - type: bind
        source: __TOKEN__
        target: /run/idesk/node_token
        read_only: true
        bind:
          create_host_path: false
    ports:
      - __PORTS__
    restart: unless-stopped
    stop_grace_period: 60s
YAML;
        $values = [
            '__UID__' => $uid,
            '__REF__' => $ref,
            '__URL__' => json_encode(str_replace('$', '$$', $url), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            '__LISTEN__' => $listen,
            '__PORT__' => (string) $port,
            '__PORTS__' => implode("\n      - ", $ports),
        ];
        $compose = strtr($service, $values + ['__DATA__' => 'relay-data', '__TOKEN__' => './node_token'])
            ."\nvolumes:\n  relay-data: {}";
        $panel = strtr($service, $values + ['__DATA__' => $directory.'/data', '__TOKEN__' => $directory.'/node_token']);

        $initialize = <<<'BASH'
[[ ! -L "$dir" ]] || exit 1
mkdir -p "$dir"
cd "$dir"
chmod 700 .
[[ ! -L node_token && ( ! -e node_token || -f node_token ) ]] || {
    echo 'Expected a regular node_token file.' >&2
    exit 1
}
if [[ -f node_token ]]; then
    IFS= read -r -p 'Replace the existing Node Token? Type YES to continue: ' confirm </dev/tty
    [[ "$confirm" == YES ]] || exit 1
fi
unset token
IFS= read -r -s -p 'Node Token: ' token </dev/tty
printf '\n'
[[ "$token" =~ ^[a-zA-Z0-9_-]{32,256}$ ]] || { echo 'Invalid Node Token' >&2; exit 1; }
tmp="$(mktemp ./node_token.XXXXXX)"
trap 'rm -f "$tmp"' EXIT
printf '%s\n' "$token" > "$tmp"
unset token
chmod 600 "$tmp"
mv -fT "$tmp" node_token
BASH;

        // Keep the original Compose project and named volume across upgrades.
        $bash = strtr(<<<'BASH'
bash <<'IDESK_DEPLOY'
set -eu
set +x
umask 077
docker compose version >/dev/null
dir="$HOME/.config/idesk/relay-__UID__"
[[ ! -L "$dir/compose.yaml" ]] || exit 1
__INITIALIZE__
cat > compose.yaml <<'IDESK_COMPOSE'
__COMPOSE__
IDESK_COMPOSE
docker compose -f compose.yaml -p idesk-__UID__ up -d --force-recreate
IDESK_DEPLOY
BASH, ['__UID__' => $uid, '__INITIALIZE__' => $initialize, '__COMPOSE__' => $compose]);

        $token = strtr(<<<'BASH'
bash <<'IDESK_TOKEN'
set -eu
set +x
umask 077
dir=__DIRECTORY__
[[ ! -L /opt/idesk && ! -L "$dir" && ! -L "$dir/data" ]] || exit 1
mkdir -p "$dir/data"
chmod 700 "$dir/data"
__INITIALIZE__
IDESK_TOKEN
BASH, ['__DIRECTORY__' => $directory, '__INITIALIZE__' => $initialize]);

        return compact('bash', 'compose', 'panel', 'token');
    }
}
