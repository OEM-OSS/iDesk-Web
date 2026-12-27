<?php

namespace App\Services;

use App\Models\RelayNode;
use Illuminate\Support\Str;

final class RelayDeployment
{
    /** The command is reusable. It must never contain a credential, even on the issue response. */
    public function command(RelayNode $node): ?string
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

        // The quoted heredocs suppress shell expansion. Compose still interprets '$' in YAML.
        return strtr(<<<'BASH'
bash <<'IDESK_DEPLOY'
set -eu
set +x
umask 077
docker compose version >/dev/null
dir="$HOME/.config/idesk/relay-__UID__"
mkdir -p "$dir"
cd "$dir"
chmod 700 .
cat > compose.yaml <<'IDESK_COMPOSE'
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
      - relay-data:/root
      - ./node_token:/run/idesk/node_token:ro
    ports:
      - __PORTS__
    restart: unless-stopped
volumes:
  relay-data: {}
IDESK_COMPOSE
unset token
IFS= read -r -s -p 'Node Token: ' token </dev/tty
printf '\n'
[[ "$token" =~ ^[a-zA-Z0-9_-]{32,256}$ ]] || { echo 'Invalid Node Token' >&2; exit 1; }
tmp="$(mktemp ./node_token.XXXXXX)"
trap 'rm -f "$tmp"' EXIT
printf '%s\n' "$token" > "$tmp"
unset token
chmod 600 "$tmp"
mv -f "$tmp" node_token
docker compose -f compose.yaml -p idesk-__UID__ up -d --force-recreate
IDESK_DEPLOY
BASH, [
            '__UID__' => $node->node_uid,
            '__REF__' => $ref,
            '__URL__' => json_encode(str_replace('$', '$$', $url), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            '__LISTEN__' => $listen,
            '__PORT__' => (string) $port,
            '__PORTS__' => implode("\n      - ", $ports),
        ]);
    }
}
