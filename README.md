<img src="public/assets/images/idesk.svg" alt="iDesk" width="88" height="88">

# iDesk Web

iDesk Web brings together a management console, the client HTTP API and
a [browser remote desktop](webclient/) at `/webclient`. The all-in-one
`oemoss/idesk` image includes [iDesk Server](https://github.com/OEM-OSS/iDesk-Server)
for ID registration and relay. You can also run the server separately.

- Manage users, device groups, roles, address books, access policies, audit
  logs, notifications, backups and client installers in English or Simplified Chinese.
- Filter devices by first registration in the past 24 hours or by missing group.
  Connection, transfer and alarm logs show the current device alias alongside its ID.
- In Logs, use the connection report to compare session durations and time
  without overlaps. Open sessions are counted separately. Group and owner
  totals use current assignments. CSV and Excel exports include up to 10,000
  session rows each.
- Use the [iDesk client](https://github.com/OEM-OSS/iDesk) or a compatible
  RustDesk client on the same service, with the correct server key and permissions.
- Connect from the device list, or issue a time-limited share link. Browser
  sessions support remote control, file transfers and a terminal where the
  remote device allows them. Video uses WebCodecs where available. WebRTC
  can use a direct path, with relay fallback. Use HTTPS and WSS.
- Automate fleet inventory with a scoped token. See the
  [admin API guide](docs/admin-api.md) for permissions and a read-only example.

## Deploy a published image

Select a published Web tag that includes these changes. Branch names alone
do not identify an image. Keep credentials in your deployment secret store.
The example below assumes `APP_URL`, `IDESK_WEB_TAG` and a unique
`IDESK_ADMIN_PASSWORD` are already in your environment.

```sh
docker run -d --name idesk --restart unless-stopped \
  -p 8080:8080 -p 21115:21115 -p 21116:21116 -p 21116:21116/udp -p 21117:21117 \
  -v idesk-data:/data -e APP_URL -e IDESK_ADMIN_PASSWORD \
  "oemoss/idesk:${IDESK_WEB_TAG:?Choose a published Web tag}"
```

This starts a new SQLite installation. For MySQL, set `DB_PASSWORD` too
and use [docker-compose.yml](docker-compose.yml) with `docker compose up -d`.
The initial user defaults to `admin`. `IDESK_ADMIN_USER` overrides it.
The bootstrap password is required for a new account and does not reset
existing users. Keep the console data volume even with an external database.

| Setting | Purpose |
| --- | --- |
| `APP_URL` | Public console URL, including https and any nonstandard port. The host supplies the default ID and relay addresses. |
| `IDESK_HTTP_PORT` | Internal console port, default 8080. Match the published container port. |
| `IDESK_HBBS_PORT` | ID service TCP and UDP port, default 21116. NAT tests use the preceding TCP port. The ID WebSocket uses the base plus two. |
| `IDESK_HBBR_PORT` | Relay TCP port, default 21117. The relay WebSocket uses the base plus two. |
| `IDESK_EMBEDDED_SERVER` | Defaults to true in Docker. Supplies the default for each unspecified role. |
| `IDESK_EMBEDDED_HBBS`, `IDESK_EMBEDDED_HBBR` | Enable the local ID and relay processes independently. The local relay requires the local ID process. |
| `IDESK_ID_SERVER`, `IDESK_RELAY_SERVER`, `IDESK_PUBLIC_KEY` | Public client endpoints and public verification key. Check saved settings in the console too. |
| `IDESK_PRIVATE_KEY_FILE` | Optional read-only mounted key for the embedded server. It must agree with any existing or staged identity. |
| `IDESK_SERVER_SECRET` | Shared server link secret for policies and web tickets. An embedded deployment persists the generated secret in `/data`. |
| `IDESK_WS_HOST`, `IDESK_WS_ID_URL`, `IDESK_WS_RELAY_URL` | Internal proxy destination and browser-visible WebSocket URLs. |
| `IDESK_CLIENT_URL_SCHEME` | Defaults to `idesk`. Choose `rustdesk` for the original desktop app. A saved console preference takes priority. |
| `IDESK_UPDATE_CHECK` | Off by default. Enable to check stable releases from OEM-OSS/iDesk-Web on GitHub. |
| `IDESK_DOWNLOADS_PATH`, `IDESK_BACKUPS_PATH` | Defaults in Docker are `/data/downloads` and `/data/backups`. |

By default, expose TCP 21115–21117 and UDP 21116 for native clients. The built-in nginx
bridges `/ws/id` and `/ws/relay` to TCP 21118 and 21119. Your outer proxy
must forward WebSocket upgrades. For an external server, configure the three
public client settings and make the bridge destination reachable. For the
server link, set the same secret on both sides and configure the server's
`IDESK_CONSOLE_URL` to reach this console. Some external servers lack this
extension. Check availability before relying on device policies or web tickets.

## Relay pool

Use a matching iDesk Server image with managed relay support. Docker runs
`php artisan idesk:bootstrap-relay-nodes` after migrations and identity recovery.
Run the same command after migrations for a standalone console. The bundled
relay binds automatically using private files in `/data/relay-local`. For a
console with just the ID service, set `IDESK_EMBEDDED_HBBS=true` and
`IDESK_EMBEDDED_HBBR=false`. Its local `/ws/relay` returns 503. With both
roles off, the original external WebSocket proxy remains available.

Review the imported addresses in **Relay nodes**. The first migration reads
the ordered list, single address or environment defaults and freezes the old
settings. An external ID service keeps its static list until takeover. Compare
any addresses defined on that host before enabling policy management.
An explicitly empty managed list disables new relay assignments.

For each additional relay, enter the public TCP address and internal listener.
Use the generated Linux deployment command and paste the one-time token at
its prompt. The node calls the console over HTTPS. Keep its data volume and
token private. Resetting a token unbinds the instance. Disabling a node
removes it from new assignments while existing sessions drain. Restart or
redeploy after listener changes. Check the applied version and TCP result.

For browsers, forward the Origin and Upgrade headers to the selected
node's WebSocket listener through TLS. Set that node's WSS URL and choose
it as the web default. The public TCP endpoint and WSS proxy must reach
the same relay. Native clients can leave the relay field empty. Enable
native WebSocket support only if the corresponding route is reachable.

For custom ports, for example `IDESK_HBBS_PORT=22116` and `IDESK_HBBR_PORT=23117`,
publish TCP 22115, 22116 and 23117 and UDP 22116 on matching host ports.
The built-in bridge uses 22118 and 23119 internally. Keep all five ports
distinct and avoid the HTTP listener and PHP-FPM on 9000. Use unprivileged
ports up to 65533. With external services these two variables point the
bridge at their corresponding WebSocket ports. They do not change the
external servers. Check explicit or saved public addresses and relay pools
when changing ports. They take priority over the generated defaults.

Configure the ID server, public key and console URL in the native client.
`/health/live` probes the app. After migration, `/health/ready` checks the
database, ID service and required policy link. Monitor `relay_pool.status`
and `relay_pool.available` separately. The ID server reports TCP reachability
from its own network. A probe override can target an internal route behind NAT.
Verify public access from a different network with a permitted direct connection
and a forced relay session after deployment.

## Upgrade, migration and rollback

Back up the database and matching data volumes together before upgrading.
Application archives preserve relay definitions and session history but exclude
node credentials. Restore, restart to rebind the local node, then issue fresh
tokens for the independent relays. For rollback restore the pre-upgrade
database, volumes and corresponding images together.

The first upgrade to browser session versioning signs existing browsers out
once. Subsequent force-logouts and password resets revoke browser sessions
on every storage driver. Restoring a backup also requires a new sign-in.
Only a first installation marked as in progress may retry an empty SQLite
database. A completed installation with missing data still fails closed.

Backing up a local server peer database requires PDO SQLite. If its snapshot
cannot be created or fails the restore checks, the backup fails without
publishing an archive. Check storage, file permissions and database health.

1. Record the old image digest, database credentials and actual volume names.
   Stop all writers. Retain an offline snapshot of the entire `/data` volume,
   the external database and any separately mounted keys, installers, server
   state and secrets. Rehearse on isolated copies. Keep the old image and
   snapshots together until the upgrade is verified.
2. Bind the correct volumes. For Compose, set `IDESK_DATA_VOLUME` and
   `IDESK_DB_VOLUME` to their actual names and retain `DB_DATABASE`,
   `DB_USERNAME` and `DB_PASSWORD`. Preserve the original `APP_KEY`,
   server link secret and signing identity. Set `IDESK_INSTALL_MODE=upgrade`
   to reject missing state, an empty migration history or an empty user table.
   The default `auto` permits first-time setup on a blank volume.
3. Existing `/data/cortendesk.sqlite` and `/data/rustdesk/` are used in place.
   Fresh installs use `/data/idesk.sqlite` and `/data/idesk-server/`. Set
   `DB_DATABASE` explicitly for a custom SQLite path. Resolve duplicate
   identities offline. The entrypoint never merges directories.
4. Optional path migration on a **stopped copy only** — rename the SQLite file
   together with any `-wal`, `-shm` and `-journal` sidecars, preserving suffixes.
   Rename the complete server directory including hidden files. Update any
   explicit mount destinations, `DB_DATABASE` and `IDESK_SERVER_DIR`. Keep
   ownership intact. Never mix the old and new directories.
5. Verify the public key, user and device counts, IDs, address books, existing
   two-factor codes, access denials, transfers and scheduled jobs. The new
   browser trust cookie requires verification again. Only display preferences
   carry over from the old web client. Saved device credentials and terminal
   identities use separate storage. To roll back, stop the new containers and
   restore the original snapshots, environment and old image together.

**Before the first restart**, check the embedded server's working directory
(`/data/idesk-server` or the existing `/data/rustdesk`). The Web container
sets `IDESK_MANAGED_SERVER=1` for the embedded server only. Check its `.env`
offline. If set, `DB_URL` must refer to `db_v2.sqlite3` in that directory.
Nonempty `IDESK_CONSOLE_URL` and `IDESK_SERVER_SECRET` values and their aliases,
`CORTENDESK_CONSOLE_URL` and `CORTENDESK_SERVER_SECRET`, must match the deployment.
A trailing slash on the URL is allowed. The new `idesk-utils check-config` command and both
services reject conflicts. Older Server tools lack this check. The container
warns in that case, so verify the settings before upgrading.
Keep secrets out of logs and support requests.

For an external console database, startup checks the core console migrations
and table structure before generating keys or migrating. An installed volume
rejects an empty or unrelated database even in `auto` mode. A matching
interrupted first installation can resume on its original database.
**Check the original volume and database pairing before the first upgrade.**
Two legacy consoles can have identical schemas. Once upgraded, the external
database and `/data/.idesk-installed` share an installation ID that survives
database host changes. An archive restore keeps the destination's ID.

An installed embedded server requires its original nonempty
`db_v2.sqlite3` even when the private key is present. If startup stops,
reattach the matching server volume. A complete, committed restore can
replace a missing peer database when its staged files pass verification.

In approved-only mode the bundled server automatically starts with
`IDESK_POLICY_FAIL_CLOSED=Y`. Devices can register while waiting for the
console. Without a valid approved-only snapshot, new session requests wait
for a live policy and must be retried. Open deployments keep the previous
startup default. When running the server separately, set this option on the
server for approved-only deployments. Check the server directory for an
explicit conflicting override before upgrading.

**After signing in**, review Settings → Server. Older versions could save
the installer builder and client protocol when an unrelated option changed.
If the builder points to `rdgen.crayoneater.org`, clear the URL to hide
the menu entry or enter your own service. Keep `rustdesk` for the original
client or enter `idesk` to open iDesk. The console displays reminders
without changing custom settings. Also review the saved SMTP sender name
and footer before sending a test message.

If your old environment explicitly sets `APP_NAME` or `MAIL_FROM_NAME`, update
them to `iDesk`. Audit log collectors should accept the `idesk_audit` JSON
marker alongside `cortendesk_audit` while deployments overlap. Enable streaming
with `IDESK_AUDIT_LOG=true` and optionally set `IDESK_AUDIT_LOG_STREAM`.

Legacy `CORTENDESK_*` settings remain available as fallbacks, including
`CORTENDESK_RUSTDESK_DIR` for `IDESK_SERVER_DIR`. The bridge also accepts
`RUSTDESK_WS_HOST`. Remove conflicting identity settings before starting.
Old `cortendesk:` Artisan commands remain aliases of `idesk:` commands.

Use `php artisan idesk:backup --no-copy` to create a local archive or
Settings → Backups to manage copies. Treat archives as secrets. Restore
accepts both `idesk-backup-*.tar` and `cortendesk-backup-*.tar`. Restore
validates and stages server files in a private directory, then commits their
digests with the console data. Restart the container to apply that batch before
the servers start. For manual installations with `IDESK_SERVER_DIR`, stop both
servers and run `php artisan idesk:apply-server-restore` before starting them.
If startup detects loose `*.restore` files from an older version, keep the
services stopped, move those files offline and verify the original snapshot.
Repeat the restore from a known archive. Check the server link secret separately.
Keep a full offline snapshot for rollback, including files outside the archive.

Off-site sync removes only archives deleted in Settings or by local retention.
Moving to an empty backup directory leaves remote history intact. A failed
deletion or a run with `--no-copy` leaves a hidden retry record beside the
local archives. The next sync checks the backup path, application key and
destination before retrying. Inspect remote storage separately after changing
any of these or manually removing files outside iDesk.

Online backups export the console tables from one database snapshot. The
server peer database has its own SQLite snapshot. For an exact common cutoff
across both databases, pause writes before taking an offline copy. A new
bundled backup requires a valid identity and peer database. Older archives
without the peer database can only reuse a valid database belonging to the
same server identity. Applying server files discards the previous policy
snapshot so the restored installation can obtain its own approval list.

New backups also contain the uploaded client installers, including unpublished
builds. Budget disk space and remote storage for their full size in each archive.
On restore, the console checks sizes and SHA-256 digests before committing the
download list and never overwrites existing files. For older archives, copy the
original downloads volume first. Builds without verifiable files remain hidden
until you upload a replacement. If a backup exceeds the web upload limit, use
the restore command with a trusted archive on disk. After restoring, sign in
again and request fresh password reset links or restart any pending SSO login.

After rotating `APP_KEY`, keep the required historical keys in
`APP_PREVIOUS_KEYS` (comma-separated) until old encrypted values are migrated.
New backups re-encrypt these values with the archived application key and
do not include the historical keys. Restoring an older archive with mixed
keys may require providing its old keys in `APP_PREVIOUS_KEYS`. Unreadable
credentials stop the operation before replacing live data.

## Manual installation

Use a release checkout with the matching `idesk-webclient` artifact from
GitHub Actions. Extract its contents into `public/rdclient/`, including
`chunks/` and license files. Use PHP 8.3+ with the Composer dependencies,
SQLite or MySQL/MariaDB, and a separate ID server and relay. Serve only
`public/`. Start with `.env.example`, set `APP_ENV=production`, `APP_DEBUG=false`,
`APP_URL`, credentials, server settings, mail and a persistent application key.
For a new database, supply `IDESK_ADMIN_PASSWORD`, run `php artisan migrate --force`,
then `php artisan db:seed --class=DockerSeeder --force`. Clear stale configuration
before changing settings, then refresh the Laravel caches. Never generate a
new application key over existing data.

Client Downloads accepts installers up to `IDESK_DOWNLOADS_MAX_MB` (default
512). nginx and PHP reject anything larger than their own limits before the
console sees it, so raise them to at least that size plus a few MB:

```nginx
client_max_body_size 528m;
fastcgi_read_timeout 3600s;  # in the PHP location: hashing a big file takes a while
```

```ini
; php.ini, or a file in PHP's conf.d; restart php-fpm afterwards
upload_max_filesize = 528M
post_max_size = 528M
max_input_time = 3600        ; receiving a large upload gets its own time budget
```

A large installer needs free disk space for the upload in flight as well as for
the stored file: nginx buffers it (`client_body_temp_path`), PHP writes it to
`upload_tmp_dir`, and the console keeps it in `storage/app/private/livewire-tmp`
until you press Save. Set `IDESK_UPLOAD_TMP` to a folder on the same disk as
the downloads folder and Save moves the file instead of copying it. The Docker
image does all of this on the data volume.

Add the Laravel scheduler to cron (log retention and other maintenance run through it; the Docker image does this automatically):

```
* * * * * cd /path/to/idesk && php artisan schedule:run >> /dev/null 2>&1
```

### Behind a reverse proxy (TLS termination)

iDesk honors `X-Forwarded-*` headers, so it works out of the box behind a
TLS-terminating proxy (Traefik, Caddy, nginx-proxy-manager, Cloudflare, …) that
forwards to the container/app over plain HTTP. Make sure your proxy passes
`X-Forwarded-Proto` (all of the above do by default) and set `APP_URL` to your
public https URL. The session cookie carries the Secure flag on every HTTPS
request, so the same console still accepts sign-in over plain HTTP on the LAN.
Set `SESSION_SECURE_COOKIE=true` only to refuse HTTP sign-in outright. No
mixed-content issues — assets are generated with the correct scheme from the
forwarded headers.

Only loopback peers are trusted by default. **Before upgrading**, set
`TRUSTED_PROXIES` to the proxy addresses as seen inside the container.
For example, use `TRUSTED_PROXIES=172.18.0.1/32` only if that is your actual
proxy or dedicated Docker gateway. Comma-separated IPv4 and IPv6 addresses
or CIDRs are accepted. Restrict access to the backend port to your proxy.
The proxy must set the scheme and client address from trusted information.
Avoid trusting a shared private network or using `*` on an exposed port.

The console and the bundled WebSocket bridge use this same list.
`IDESK_WS_TRUSTED_PROXIES` separately controls the hop from the bridge to
the embedded daemons. Leave that at its loopback default for the bundled setup.

Getting this wrong is worth more than a wrong column in a log: every request
then appears to come from the proxy, so devices all record the same
`last_online_ip` **and** the per-address sign-in limiter treats every user as
one address, which can lock real users out.

### WebSocket bridge for the web client

Browsers can't open raw TCP to hbbs/hbbr, so the web client speaks WebSocket.

**Running the Docker image?** You do not need the block below. The container
already bridges `/ws/id` and `/ws/relay` to hbbs/hbbr itself — point your proxy
at the container on 8080 for *all* paths and make sure it forwards WebSocket
upgrade headers. The snippet below is for a **manual/VM install**, where hbbs
and hbbr are reachable on the host.

For a manual install, add to your TLS server block (adjust the upstream host if hbbs runs elsewhere):

```nginx
location = /ws/id {
    proxy_pass http://127.0.0.1:21118/;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 3600s;
}
location = /ws/relay {
    proxy_pass http://127.0.0.1:21119/;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_read_timeout 3600s;
}
```

## Release and maintenance

[Tests](.github/workflows/tests.yml) checks installation paths, PHP on
SQLite, MySQL and MariaDB, languages, TypeScript and the browser bundle.
[Docker image](.github/workflows/docker-release.yml) runs those jobs before
assembling linux/amd64 and linux/arm64 images. The browser bundle comes
from the locked sources at the same revision. Generated bundles are excluded
from Git. Keep the license files with the matching artifact.

Publish Server before Web. Manual runs on `test` pull `oemoss/idesk-server:test`
and replace only `oemoss/idesk:test`. Manual runs on `main` and stable releases
pull Server `latest` and publish Web `latest` plus the full `X.Y.Z` version.
The optional Web version on `main` and stable release tags must match
`VERSION` (a leading `v` is accepted). Other refs, prereleases and
`validate_only` runs do not publish images. Standalone
Dockerfile builds default to Server `test` unless `SERVER_VERSION` is set.

The optional `server_version` input selects an existing Server tag. Stable
builds accept only `latest` or a full release version. The workflow resolves
the tag once, verifies both Linux platforms, and uses the same index digest
for the restore test and the final image. Inspect `IDESK_SERVER_REF` in the
container to identify the bundled Server. Pull and recreate the container
when updating a moving tag. Keep the data volume attached.

The About dialog shows the Web build tag, channel and API version.
Each GitHub build sets `IDESK_BUILD_VERSION`, `IDESK_BUILD_CHANNEL` and
`IDESK_BUILD_SHA`. Only a stable release shows the publication date from
`IDESK_RELEASED_AT`. Candidates and prereleases skip stable update comparisons.
Manual deployments can supply the same metadata with a full 40-character
commit SHA to derive the cache key, or rely on file modification times.
`GET /api/version` still reports the compatibility version from `VERSION`
or the `IDESK_API_VERSION` override.

## Attribution

iDesk Web is derived from [CortenDesk 1.24.2](https://github.com/marcpope/cortendesk/tree/v1.24.2)
by Marc Pope and contributors. It is distributed under [AGPL-3.0-only](LICENSE).
See [NOTICE](NOTICE) for third-party assets and the RustDesk protocol
definitions. This project is independent of RustDesk and Purslane Ltd.
