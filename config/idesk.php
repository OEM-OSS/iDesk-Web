<?php

$version = trim((string) @file_get_contents(base_path('VERSION'))) ?: '0.0.0';
$channel = env('IDESK_BUILD_CHANNEL') ?: 'source';
$tag = (string) env('IDESK_BUILD_VERSION', '');
$revision = (string) env('IDESK_BUILD_SHA', '');
$published = substr((string) env('IDESK_RELEASED_AT', ''), 0, 10);
$date = $channel === 'release' ? DateTimeImmutable::createFromFormat('!Y-m-d', $published) : null;
$roles = \App\Support\IDeskEnvironment::embeddedRoles();

return [
    // Keep GET /api/version independent of the deployed Web image and its release channel.
    'api_version' => \App\Support\IDeskEnvironment::get('API_VERSION', '1.24.4'),
    'build_version' => preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/D', $tag) ? $tag : $version,
    'build_channel' => $channel,
    'server_ref' => env('IDESK_SERVER_REF', env('IDESK_SERVER_VERSION', '')),
    'build_sha' => preg_match('/^[0-9a-f]{40}$/D', $revision) ? $revision : null,
    'released_at' => $date && $date->format('Y-m-d') === $published ? $published : null,
    'install_mode' => \App\Support\IDeskEnvironment::get('INSTALL_MODE', 'auto'),
    'force_password_change' => filter_var(\App\Support\IDeskEnvironment::get('FORCE_PASSWORD_CHANGE', true), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | iDesk infrastructure this console fronts
    |--------------------------------------------------------------------------
    | The hbbs (ID/rendezvous) and hbbr (relay) servers, and the server's
    | public key (contents of id_ed25519.pub). Used for web-client bootstrap
    | and shown on the Settings screen.
    */
    'id_server' => \App\Support\IDeskEnvironment::get('ID_SERVER', ''),
    'relay_server' => \App\Support\IDeskEnvironment::get('RELAY_SERVER', ''),
    'relay_server_derived' => filter_var(env('IDESK_RELAY_SERVER_DERIVED', false), FILTER_VALIDATE_BOOL),
    'web_relay_server' => (string) \App\Support\IDeskEnvironment::get('WEB_RELAY_SERVER', ''),
    // Identity, peer database and restore operations follow the ID server.
    'embedded_server' => $roles['hbbs'],
    'embedded_hbbs' => $roles['hbbs'],
    'embedded_hbbr' => $roles['hbbr'],
    'relay_local_dir' => '/data/relay-local',
    // Internal listeners are independent of the addresses advertised to clients.
    'http_port' => (int) \App\Support\IDeskEnvironment::get('HTTP_PORT', 8080),
    'hbbs_port' => (int) \App\Support\IDeskEnvironment::get('HBBS_PORT', 21116),
    'hbbr_port' => (int) \App\Support\IDeskEnvironment::get('HBBR_PORT', 21117),
    // Trimmed: id_ed25519.pub is written without a trailing newline, so a key
    // that arrives with surrounding whitespace picked it up in transit (an
    // editor, a copy-paste, a heredoc in a compose file). The comparison is
    // exact, and the resulting failure is indistinguishable from a genuinely
    // wrong key — clients simply refuse to connect.
    'public_key' => trim((string) \App\Support\IDeskEnvironment::get('PUBLIC_KEY', '')),
    // A public key filled in at container startup is not an operator pin.
    'public_key_derived' => filter_var(env('IDESK_PUBLIC_KEY_DERIVED', false), FILTER_VALIDATE_BOOL),
    'private_key_file' => (string) \App\Support\IDeskEnvironment::get('PRIVATE_KEY_FILE', ''),
    'mounted_public_key' => (string) env('IDESK_MOUNTED_PUBLIC_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Server link
    |--------------------------------------------------------------------------
    | Shared secret between this console and iDesk Server (hbbs 1.1.0+).
    | hbbs uses it to fetch the device policy and report LAN addresses; the
    | console uses it to sign web client tickets. Empty turns the link off.
    | The Docker image generates one into /data on first boot.
    */
    'server_secret' => trim((string) \App\Support\IDeskEnvironment::get('SERVER_SECRET', '')),

    /*
    |--------------------------------------------------------------------------
    | Web client
    |--------------------------------------------------------------------------
    | Absolute URL of the static V1 web client (served by nginx, not this
    | app). Must be plain http — browsers block ws:// connections to
    | hbbs/hbbr from an https page. Empty hides the sidebar link.
    */
    'csp_report_only' => filter_var(\App\Support\IDeskEnvironment::get('CSP_REPORT_ONLY', false), FILTER_VALIDATE_BOOL),
    'webclient_url' => \App\Support\IDeskEnvironment::get('WEBCLIENT_URL', ''),

    /*
    |--------------------------------------------------------------------------
    | Native web client (V2)
    |--------------------------------------------------------------------------
    | The in-browser client served by this app at /webclient (assets in
    | public/rdclient). WebSocket endpoints for hbbs/hbbr behind the nginx
    | TLS proxy; when empty they are derived from id_server as
    | wss://<host>/ws/id and wss://<host>/ws/relay. The flag gates the
    | "Connect" links in the device list.
    */
    'native_webclient' => filter_var(\App\Support\IDeskEnvironment::get('NATIVE_WEBCLIENT', true), FILTER_VALIDATE_BOOL),
    'webclient_public_stun' => filter_var(env('IDESK_WEBCLIENT_PUBLIC_STUN', false), FILTER_VALIDATE_BOOL),
    'ws_id_url' => \App\Support\IDeskEnvironment::get('WS_ID_URL', ''),
    'ws_relay_url' => \App\Support\IDeskEnvironment::get('WS_RELAY_URL', ''),

    // Public networks (comma-separated CIDRs) whose NAT does not hairpin. A
    // browser whose public address is in one of them does not send it to a
    // device behind the same NAT, which would only get ICMP errors back from
    // it (a RustDesk 1.5 device on Windows then drops WebRTC altogether). The
    // device still learns the browser's address from its connectivity checks.
    'webrtc_hairpin_cidrs' => (string) \App\Support\IDeskEnvironment::get('WEBRTC_HAIRPIN_CIDRS', ''),

    // Share links.
    'share_links' => filter_var(\App\Support\IDeskEnvironment::get('SHARE_LINKS', true), FILTER_VALIDATE_BOOL),

    /*
    | Let the native web client sign in with a password kept in an address
    | book the user can read (shared-book passwords, own personal-book
    | hashes), as the desktop client does. The browser gets only the salted
    | hash for the device it is connecting to; each use is audit-logged.
    | Set false to always ask for the password.
    */
    'webclient_address_book_passwords' => filter_var(\App\Support\IDeskEnvironment::get('WEBCLIENT_AB_PASSWORDS', true), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Audit log stream
    |--------------------------------------------------------------------------
    | Also write every audit record (console actions, sign-ins, sessions, file
    | transfers, alarms, admin-API token use) as one JSON line to the log
    | channel `idesk_audit` (stderr, or IDESK_AUDIT_LOG_STREAM), for
    | a log shipper.
    */
    'audit_log' => filter_var(\App\Support\IDeskEnvironment::get('AUDIT_LOG', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Presence
    |--------------------------------------------------------------------------
    | Seconds without a heartbeat before a device counts as offline.
    | Stock clients heartbeat roughly every 15 seconds.
    */
    'online_window' => \App\Support\IDeskEnvironment::get('ONLINE_WINDOW', 60),

    /*
    |--------------------------------------------------------------------------
    | Log retention
    |--------------------------------------------------------------------------
    | Days to keep audit/log rows (connections, file transfers, logins,
    | alarms). 0 = keep forever. Overridable per-install in Settings; pruned
    | nightly by idesk:prune-logs.
    */
    'log_retention_days' => \App\Support\IDeskEnvironment::get('LOG_RETENTION_DAYS', 365),

    /*
    |--------------------------------------------------------------------------
    | Apprise notifications
    |--------------------------------------------------------------------------
    | HTTP timeout in seconds for notifications the scheduler sends (device
    | offline/recovery and retries). Sends made while handling a request
    | always use 3 seconds. Clamped to 1-60.
    */
    'notifications' => [
        'scheduled_timeout' => (int) \App\Support\IDeskEnvironment::get('NOTIFY_TIMEOUT', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Build Installers
    |--------------------------------------------------------------------------
    | URL the sidebar "Build Installers" entry opens (an rdgen instance).
    | Overridable per-install in Settings; empty hides the menu entry.
    */
    'rdgen_url' => \App\Support\IDeskEnvironment::get('RDGEN_URL', ''),

    /*
    |--------------------------------------------------------------------------
    | Client URL scheme
    |--------------------------------------------------------------------------
    | Scheme of the "open in iDesk" links. A client built with rdgen under
    | another app name registers that name, lowercased, instead of "idesk".
    | Overridable per-install in Settings.
    */
    'client_url_scheme' => \App\Support\IDeskEnvironment::get('CLIENT_URL_SCHEME', 'idesk'),

    /*
    |--------------------------------------------------------------------------
    | Client Downloads
    |--------------------------------------------------------------------------
    | Installers uploaded under System -> Client Downloads and offered on the
    | public /downloads page.
    |
    | downloads_max_kb is the largest installer the console accepts. Set it
    | with IDESK_DOWNLOADS_MAX_MB (default 512); the older
    | IDESK_DOWNLOADS_MAX_KB still works when the MB one is unset.
    |
    | Every layer an upload passes through must allow it. The Docker image
    | derives nginx client_max_body_size and PHP upload_max_filesize /
    | post_max_size from the same variable at boot (docker/entrypoint.sh). A
    | manual install has to raise those three by hand (README, "Manual
    | installation"); past them the request dies before Laravel sees it and
    | the operator gets a broken page instead of a validation error.
    |
    | downloads_on_login controls only the icon row under the sign-in form; the
    | /downloads page itself is always reachable (unpublish the builds to empty
    | it).
    */
    'downloads_max_kb' => is_numeric(\App\Support\IDeskEnvironment::get('DOWNLOADS_MAX_MB'))
        ? (int) \App\Support\IDeskEnvironment::get('DOWNLOADS_MAX_MB') * 1024
        : (int) \App\Support\IDeskEnvironment::get('DOWNLOADS_MAX_KB', 512 * 1024),
    // Internal nginx location that serves IDESK_DOWNLOADS_PATH (the Docker
    // image sets it). Empty: files stream through PHP.
    'downloads_accel' => \App\Support\IDeskEnvironment::get('DOWNLOADS_ACCEL', ''),
    'downloads_on_login' => filter_var(\App\Support\IDeskEnvironment::get('DOWNLOADS_ON_LOGIN', true), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    | Where Settings -> Backups writes its archives (one .tar or .tar.enc per backup, the
    | database, settings and server files inside). The Docker image points it
    | into the /data volume. server_dir is the embedded ID server's data
    | directory (key pair and peer database); empty when the server runs
    | elsewhere, in which case backups carry the database only.
    */
    // BackupCipher reads IDESK_BACKUP_PASSPHRASE at runtime only, after the file.
    'backup_key_file' => (string) env('IDESK_BACKUP_KEY_FILE', ''),
    'backup_require_encryption' => filter_var(env('IDESK_BACKUP_REQUIRE_ENCRYPTION', false), FILTER_VALIDATE_BOOL),
    'backups_path' => \App\Support\IDeskEnvironment::get('BACKUPS_PATH', storage_path('app/private/backups')),
    'server_dir' => rtrim((string) \App\Support\IDeskEnvironment::get('SERVER_DIR', ''), '/'),

    /*
    |--------------------------------------------------------------------------
    | OIDC break-glass switch
    |--------------------------------------------------------------------------
    | Set IDESK_OIDC_DISABLED=true to turn single sign-on off from the
    | shell, without database access. Everything else about SSO is configured
    | in Settings → SSO; this exists purely so a misconfigured provider can
    | never permanently lock an operator out of their own console. Turning SSO
    | off also re-enables password sign-in, whatever the stored settings say.
    */
    'oidc_disabled' => filter_var(\App\Support\IDeskEnvironment::get('OIDC_DISABLED', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Update check
    |--------------------------------------------------------------------------
    | Opt in to checking stable iDesk Web releases on GitHub to show an
    | "update available" badge. IDESK_UPDATE_CHECK=false stops the request
    | and hides the badge and the release status line, for installs that must
    | not call out or that get their updates from a packager.
    */
    'update_check' => filter_var(\App\Support\IDeskEnvironment::get('UPDATE_CHECK', false), FILTER_VALIDATE_BOOL),
];
