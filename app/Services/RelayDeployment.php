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

    /** @return array{bash:string,compose:string,panel:string,token:string,wss:string,uninstall:string}|null */
    public function templates(RelayNode $node, #[\SensitiveParameter] ?string $issuedToken = null): ?array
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
            // IP-based native WS already exposes this host port to the local proxy.
            $proxyPort = $public + 2;
            $ports[] = '"'.$proxyPort.':'.($port + 2).'"';
        } else {
            // A proxy can be set up before the administrator saves a WSS URL.
            $proxyPort = $public === $port + 2 ? $port : $port + 2;
            $ports[] = '"127.0.0.1:'.$proxyPort.':'.($port + 2).'"';
        }

        $uid = strtolower($node->node_uid);
        $directory = '/opt/idesk/relay-'.$uid;
        // The quoted heredocs suppress shell expansion. Compose still interprets '$' in YAML.
        $service = <<<'YAML'
# Controller Ed25519 key change (409): verify the key and reset the token.
# Stop the relay and clear its dedicated volume or remove both files from
# /root/relay (node_snapshot.json and instance_uid) before registering again.
name: idesk-__UID__
services:
  relay:
    image: oemoss/idesk-server:__REF__
    # For X-Forwarded-For, append "--trusted-proxies" and the exact proxy CIDRs
    # to this command. Keep the listener inaccessible to untrusted proxies.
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

        // Select the token writer before substituting untrusted values. Never interpolate twice.
        $prefill = preg_match('/\A[a-zA-Z0-9_-]{32,256}\z/', $issuedToken ?? '');
        $write = $prefill ? str_replace('__ISSUED__', $issuedToken, <<<'SH'
cat <<'IDESK_NODE_TOKEN_EOF' > "$tmp"
__ISSUED__
IDESK_NODE_TOKEN_EOF
SH) : $this->fragment('read-token');
        $common = [
            '__UID__' => $uid,
            '__PRELUDE__' => $this->fragment('prelude'),
            '__DOCKER__' => $this->fragment('docker'),
        ];
        $writer = str_replace('__WRITE__', $write, $this->fragment('write-token'));
        $bash = strtr($this->fragment('install'), $common + [
            '__INSTALL_DOCKER__' => $this->fragment('install-docker'),
            '__COMPOSE__' => $compose,
            '__INITIALIZE__' => $writer,
            '__REUSE__' => $prefill ? 'no' : 'yes',
        ]);
        $token = strtr($this->fragment('initialize'), $common + [
            '__INITIALIZE__' => $writer,
            '__CONFIRM__' => $prefill ? '' : <<<'SH'
if [ -f ./node_token ]; then
    printf 'Replace the existing Node Token? Type YES to continue: ' >/dev/tty
    IFS= read -r confirm </dev/tty
    [ "$confirm" = YES ] || exit 1
fi
SH,
        ]);
        $uninstall = strtr($this->fragment('uninstall'), $common);
        $wss = $this->proxy((string) $node->ws_url, $proxyPort);

        return compact('bash', 'compose', 'panel', 'token', 'wss', 'uninstall');
    }

    private function fragment(string $name): string
    {
        return rtrim(file_get_contents(resource_path("relay-deployment/{$name}.sh")));
    }

    private function proxy(string $url, int $port): string
    {
        $raw = RelayNodeValidation::validUrl($url, 'wss') ? (parse_url($url, PHP_URL_PATH) ?? '/') : '';
        $path = rtrim($raw, '/');
        // Only plain path segments may become part of an unquoted nginx directive.
        if (! preg_match('#\A(?:/(?!\.{1,2}(?:/|$))[a-zA-Z0-9._~-]+)+\z#', $path)) {
            $path = '/ws/relay';
        }

        return strtr(<<<'NGINX'
location __LOCATION__ {
    proxy_pass http://127.0.0.1:__PORT__/;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    # hbbr honors this chain only for explicitly trusted proxy addresses.
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 3600s;
    proxy_send_timeout 3600s;
    proxy_buffering off;
}
NGINX, ['__LOCATION__' => $raw === '/' ? '= /' : '^~ '.$path, '__PORT__' => (string) $port]);
    }
}
