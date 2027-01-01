<?php

namespace App\Livewire;

use App\Console\Commands\PruneLogs;
use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\AlarmLog;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DevicePresenceSnooze;
use App\Models\NotificationDelivery;
use App\Models\RelayNode;
use App\Models\Setting;
use App\Models\UserGroup;
use App\Services\AdvertisedRelays;
use App\Services\AppriseNotifications;
use App\Services\DeviceEnrollment;
use App\Services\MailSettings;
use App\Services\OidcService;
use App\Services\RelayLimits;
use App\Services\RelayNodeManager;
use App\Services\RelayNodeValidation;
use App\Services\RelayPool;
use App\Services\ServerLink;
use App\Support\ClientLink;
use App\Support\IceServers;
use App\Support\LoginEmailVerification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

class SettingsPage extends Component
{
    use AuthorizesConsole;

    // Active settings tab — held server-side so it survives the Livewire morph
    // after a save (Bootstrap's JS tab state would reset on re-render).
    #[Url(except: 'server')]
    public string $tab = 'server';

    public string $idServer = '';

    public string $relayServer = '';

    public string $publicKey = '';

    public int $onlineWindow = 60;

    public string $rdgenUrl = '';

    public string $clientUrlScheme = '';

    #[Locked]
    public bool $originalClient = false;

    /** Whether the sign-in page links to the published client downloads. */
    public bool $downloadsOnLogin = false;

    private const RETENTION_FIELDS = [
        'sessions' => 'logRetentionSessionsDays',
        'security' => 'logRetentionSecurityDays',
        'audit' => 'logRetentionAuditDays',
    ];

    public mixed $logRetentionDays = 365;

    public mixed $logRetentionSessionsDays = null;

    public mixed $logRetentionSecurityDays = null;

    public mixed $logRetentionAuditDays = null;

    #[Locked]
    public ?array $prunePreview = null;

    public bool $requireDeviceApproval = false;

    /** Approve a pending device when its client signs in with a user account (issue #95). */
    public bool $autoApproveSignedIn = false;

    public bool $newDevicesIncomingOnly = false;

    public bool $webClientWebRtc = true;

    public bool $webClientPublicStun = true;

    public bool $webClientWebRtcRelayOnly = false;

    public string $webClientIceServers = '';

    #[Locked]
    public bool $webClientIceServersSet = false;

    public bool $clearWebClientIceServers = false;

    /** Device group every first-seen device lands in; 0 = none (issue #97). */
    public int $defaultDeviceGroupId = 0;

    public bool $serverIpMatch = false;

    /** Who may use the ID server (issue #81): ServerLink::MODE_OPEN or MODE_APPROVED. */
    public string $serverAccessMode = ServerLink::MODE_APPROVED;

    public string $registerAuthMode = 'strict';

    public string $relayTicketMode = 'required';

    public bool $twoFactorRequired = false;

    public bool $twoFactorRequiredAdmins = false;

    /** @var array<int, array{address: string, geo: string}> */
    public array $relayServers = [];

    /** Relays the bundled ID server hands to clients now (#181); null when it does not answer or runs elsewhere. */
    public ?array $relaysLive = null;

    /** Bandwidth limits of the bundled relay (#128), in Mb/s, minutes and percent. */
    public array $relayLimits = RelayLimits::DEFAULTS;

    /** What the running relay reports; null when it does not answer. */
    public ?array $relayLive = null;

    /** Saved limits differ from what the relay runs (it was restored, or edited by hand). */
    public bool $relayLimitsDrift = false;

    /** Outcome of the last relay save: '', 'applied' or 'pending'. */
    public string $relayLimitsResult = '';

    // ---- Single sign-on (PLAN D3) ----------------------------------------

    public bool $oidcEnabled = false;

    public string $oidcDiscoveryUrl = '';

    public string $oidcPublicBaseUrl = '';

    public string $oidcClientId = '';

    /** Write-only. Left blank on load; a blank value on save keeps the stored secret. */
    public string $oidcClientSecret = '';

    /** Whether a secret is already stored, so the UI can say so without revealing it. */
    #[Locked]
    public bool $oidcClientSecretSet = false;

    public string $oidcScopes = '';

    public string $oidcButtonLabel = '';

    public string $oidcNewUserPolicy = 'deny';

    public bool $oidcDefaultAdmin = false;

    public int $oidcDefaultGroupId = 0;

    public string $oidcAllowedDomains = '';

    /** Opt-in strictness: refuse unless the provider asserts email_verified. */
    public bool $oidcRequireVerifiedEmail = false;

    public bool $oidcLogoutEnabled = false;

    public bool $oidcDisableLocalLogin = false;

    public string $oidcTestMessage = '';

    public bool $oidcTestOk = false;

    // ---- Outbound email / SMTP (PLAN D1) ---------------------------------

    public bool $smtpEnabled = false;

    public string $smtpHost = '';

    public int $smtpPort = 587;

    public string $smtpEncryption = 'starttls';

    public string $smtpUsername = '';

    public bool $smtpSkipCertCheck = false;

    /** Write-only. Left blank on load; a blank value on save keeps the stored password. */
    public string $smtpPassword = '';

    /** Whether a password is already stored, so the UI can say so without revealing it. */
    public bool $smtpPasswordSet = false;

    public string $smtpFromAddress = '';

    public string $smtpFromName = '';

    public string $smtpFooter = '';

    public string $smtpTestTo = '';

    public string $smtpTestMessage = '';

    public bool $smtpTestOk = false;

    /** Emailed 6-digit code on a browser the console has not seen before. */
    public bool $emailLoginVerification = false;

    // ---- Apprise notifications -------------------------------------------

    public bool $appriseEnabled = false;

    /** Write-only saved transport fields; blank preserves encrypted values. */
    public string $appriseEndpoint = '';

    public string $appriseMode = 'config';

    public string $appriseConfigKey = '';

    public string $appriseUrls = '';

    public bool $appriseEndpointSet = false;

    public bool $appriseConfigKeySet = false;

    public bool $appriseUrlsSet = false;

    public int $appriseCooldownMinutes = 15;

    /** Extra minutes a device must remain offline before an alert is sent. */
    public int $appriseOfflineGraceMinutes = 0;

    /** Device or group selected for a bounded presence-alert maintenance window. */
    public string $presenceSnoozeTargetType = DevicePresenceSnooze::TARGET_DEVICE;

    public int $presenceSnoozeTargetId = 0;

    public int $presenceSnoozeMinutes = 60;

    /** @var array<string, bool> */
    public array $appriseEvents = [];

    /** @var array<string, string> */
    public array $appriseScopes = [];

    /** @var array<string, array<int, int|string>> */
    public array $appriseScopeGroups = [];

    /** @var array<string, array<int, int|string>> */
    public array $appriseScopeDevices = [];

    public string $appriseTestMessage = '';

    public bool $appriseTestOk = false;

    public int $emailTrustedDeviceDays = 30;

    public bool $saved = false;

    public bool $serverDefaultsRestored = false;

    public string $pruneResult = '';

    public function boot(): void
    {
        $this->authorizeConsole('setting', 'r');
    }

    public function mount(): void
    {
        // "View" opens the screen read-only; every mutator below re-checks for
        // "Manage" (PLAN D4). Nothing loaded here is a decrypted secret — only
        // *Set booleans — so a view-only role cannot read the SSO or SMTP
        // credentials out of the component state. Keep it that way: any future
        // card that hydrates a plaintext secret into a public property would
        // leak it to a view-only role.

        // Only an explicit override belongs in the form. Saving another tab
        // must not pin the ID server inherited from IDESK_ID_SERVER or APP_URL.
        $this->idServer = trim((string) Setting::get('id_server'));
        $this->publicKey = Setting::server('public_key');
        $this->onlineWindow = (int) (Setting::get('online_window', (string) config('idesk.online_window')) ?: 60);
        $this->rdgenUrl = Setting::get('rdgen_url', config('idesk.rdgen_url')) ?? '';
        $this->displayClientScheme(ClientLink::scheme());
        $this->downloadsOnLogin = Setting::get('downloads_on_login', config('idesk.downloads_on_login') ? '1' : '0') === '1';
        $retention = PruneLogs::settings();
        $this->logRetentionDays = $retention['days'];
        foreach (self::RETENTION_FIELDS as $tier => $field) {
            $this->{$field} = $retention[$tier];
        }
        $this->requireDeviceApproval = (bool) Setting::get('require_device_approval', '0');
        $this->autoApproveSignedIn = DeviceEnrollment::autoApproveSignedIn();
        $this->newDevicesIncomingOnly = DeviceEnrollment::newDevicesIncomingOnly();
        $this->webClientWebRtc = Setting::get(IceServers::SETTING_WEB_CLIENT, '1') === '1';
        $this->webClientPublicStun = IceServers::allowPublicStun();
        $this->webClientWebRtcRelayOnly = IceServers::relayOnly();
        $this->webClientIceServersSet = trim((string) Setting::get(IceServers::SETTING_WEB_CLIENT_SERVERS, '')) !== '';
        $this->defaultDeviceGroupId = DeviceEnrollment::defaultGroup()?->id ?? 0;
        $this->serverAccessMode = ServerLink::mode();
        $this->registerAuthMode = ServerLink::registerAuthMode();
        $this->relayTicketMode = RelayNodeManager::ticketMode();
        $this->serverIpMatch = ServerLink::ipMatch();
        $this->twoFactorRequired = Setting::get('two_factor_required', '0') === '1';
        $this->twoFactorRequiredAdmins = Setting::get('two_factor_required_admins', '0') === '1';

        $isAdmin = (bool) auth()->user()->is_admin;
        if ($isAdmin) {
            $this->oidcEnabled = Setting::get('oidc_enabled', '0') === '1';
            $this->oidcDiscoveryUrl = Setting::get('oidc_discovery_url', '') ?? '';
            $this->oidcPublicBaseUrl = Setting::get('oidc_public_base_url', '') ?? '';
            $this->oidcClientId = Setting::get('oidc_client_id', '') ?? '';
            $this->oidcClientSecretSet = trim((string) Setting::get('oidc_client_secret', '')) !== '';
            $this->oidcScopes = Setting::get('oidc_scopes', 'openid email profile') ?? '';
            $this->oidcButtonLabel = Setting::get('oidc_button_label', '') ?? '';
            $this->oidcNewUserPolicy = Setting::get('oidc_new_user_policy', 'deny') ?? 'deny';
            $this->oidcDefaultAdmin = Setting::get('oidc_default_admin', '0') === '1';
            $this->oidcDefaultGroupId = (int) (Setting::get('oidc_default_group_id', '0') ?: 0);
            $this->oidcAllowedDomains = Setting::get('oidc_allowed_domains', '') ?? '';
            $this->oidcRequireVerifiedEmail = Setting::get('oidc_require_verified_email', '0') === '1';
            $this->oidcLogoutEnabled = Setting::get('oidc_logout_enabled', '0') === '1';
            $this->oidcDisableLocalLogin = Setting::get('oidc_disable_local_login', '0') === '1';

            $this->smtpEnabled = Setting::get('smtp_enabled', '0') === '1';
            $this->smtpHost = Setting::get('smtp_host', '') ?? '';
            $this->smtpPort = (int) (Setting::get('smtp_port', '587') ?: 587);
            $this->smtpEncryption = Setting::get('smtp_encryption', 'starttls') ?? 'starttls';
            $this->smtpUsername = Setting::get('smtp_username', '') ?? '';
            $this->smtpSkipCertCheck = Setting::get('smtp_skip_cert_check', '0') === '1';
            $this->smtpPasswordSet = trim((string) Setting::get('smtp_password', '')) !== '';
            $this->smtpFromAddress = Setting::get('smtp_from_address', '') ?? '';
            $this->smtpFromName = Setting::get('smtp_from_name', '') ?? '';
            $this->smtpFooter = Setting::get('smtp_footer', '') ?? '';
            $this->smtpTestTo = (string) (auth()->user()?->email ?: '');

            $this->appriseEnabled = Setting::get('apprise_enabled', '0') === '1';
            $this->appriseMode = Setting::get('apprise_delivery_mode', 'config') === 'urls' ? 'urls' : 'config';
            $this->appriseEndpointSet = trim((string) Setting::get('apprise_endpoint', '')) !== '';
            $this->appriseConfigKeySet = trim((string) Setting::get('apprise_config_key', '')) !== '';
            $this->appriseUrlsSet = trim((string) Setting::get('apprise_urls', '')) !== '';
        }

        $this->emailLoginVerification = Setting::get('email_login_verification', '0') === '1';
        $this->emailTrustedDeviceDays = (int) (Setting::get('email_trusted_device_days', '30') ?: 30);

        $this->appriseCooldownMinutes = (int) (Setting::get('apprise_cooldown_minutes', '15') ?: 15);
        $this->appriseOfflineGraceMinutes = (int) (Setting::get('apprise_offline_grace_minutes', '0') ?: 0);
        foreach (AppriseNotifications::EVENTS as $event => $_label) {
            $suffix = str_replace('.', '_', $event);
            $this->appriseEvents[$suffix] = Setting::get('apprise_event_'.$suffix, '0') === '1';
            if (! $isAdmin) {
                continue;
            }
            $this->appriseScopes[$suffix] = Setting::get('apprise_scope_'.$suffix, 'all') === 'selected' ? 'selected' : 'all';
            $this->appriseScopeGroups[$suffix] = json_decode((string) Setting::get('apprise_scope_groups_'.$suffix, '[]'), true) ?: [];
            $this->appriseScopeDevices[$suffix] = json_decode((string) Setting::get('apprise_scope_devices_'.$suffix, '[]'), true) ?: [];
        }

        if (app(RelayPool::class)->migrated()) {
            return;
        }
        $this->relayServer = Setting::server('relay_server');
        $this->loadRelayLimits();
        $this->relaysLive = AdvertisedRelays::available() ? app(AdvertisedRelays::class)->live() : null;

        $stored = json_decode(Setting::get('relay_servers', '') ?: '[]', true);
        $this->relayServers = is_array($stored) ? array_values(array_map(fn ($r) => [
            'address' => (string) ($r['address'] ?? ''),
            'geo' => (string) ($r['geo'] ?? ''),
        ], $stored)) : [];
    }

    private function displayClientScheme(string $scheme): void
    {
        $this->originalClient = $scheme === ClientLink::LEGACY;
        $this->clientUrlScheme = $this->originalClient ? '' : $scheme;
    }

    private function loadRelayLimits(): void
    {
        if (! RelayLimits::available()) {
            return;
        }
        $limits = app(RelayLimits::class);
        $saved = $limits->saved();
        $this->relayLive = $limits->live();
        $this->relayLimits = $saved ?? $this->relayLive ?? RelayLimits::DEFAULTS;
        $this->relayLimitsDrift = $saved !== null && $this->relayLive !== null && $saved != $this->relayLive;
    }

    public function saveRelayLimits(): void
    {
        $this->authorizeLegacyRelayWrite();
        if (! RelayLimits::available()) {
            return;
        }

        $this->tab = 'server';
        $this->validate(collect(RelayLimits::RULES)->mapWithKeys(fn ($rule, $field) => ['relayLimits.'.$field => $rule])->all());

        $applied = app(RelayLimits::class)->save($this->relayLimits);
        $l = RelayLimits::normalize($this->relayLimits);
        ConsoleAudit::record('settings.relay-limits', sprintf(
            'Relay limits set to %d Mb/s per session, %d Mb/s total, %s',
            $l['single'], $l['total'],
            $l['slowDown'] ? sprintf('%d Mb/s after %d min above %d%%', $l['slowTo'], $l['slowAfter'], $l['slowAbove']) : 'no slowdown',
        ), 'settings', null);

        $this->loadRelayLimits();
        $this->relayLimitsResult = $applied ? 'applied' : 'pending';
    }

    /** Fill the form with hbbr's built-in values; nothing changes until Save. */
    public function resetRelayLimits(): void
    {
        $this->authorizeLegacyRelayWrite();

        $this->relayLimits = RelayLimits::DEFAULTS;
        $this->resetValidation();
    }

    /** Append a blank relay row for the operator to fill in. */
    public function addRelay(): void
    {
        $this->authorizeLegacyRelayWrite();

        $this->relayServers[] = ['address' => '', 'geo' => ''];
    }

    /** Drop a relay row and re-index the list. */
    public function removeRelay(int $index): void
    {
        $this->authorizeLegacyRelayWrite();

        unset($this->relayServers[$index]);
        $this->relayServers = array_values($this->relayServers);
    }

    private function authorizeLegacyRelayWrite(): void
    {
        $this->authorizeConsole('setting', 'rw');
        abort_if(app(RelayPool::class)->migrated(), 403);
    }

    /**
     * Which tab renders a validated field. One validate() spans every tab, so
     * a failure can belong to a pane the operator is not looking at — save()
     * jumps there, or the only visible symptom is a Save button that does
     * nothing (#18's reporter met this shape on the security tab).
     */
    private static function tabForField(string $field): ?string
    {
        $root = strtok($field, '.');

        return match (true) {
            str_starts_with($root, 'oidc') => 'sso',
            str_starts_with($root, 'smtp') => 'email',
            str_starts_with($root, 'apprise') => 'notifications',
            $root === 'logRetentionDays' || in_array($root, self::RETENTION_FIELDS, true) => 'maintenance',
            in_array($root, ['twoFactorRequired', 'twoFactorRequiredAdmins', 'emailLoginVerification', 'emailTrustedDeviceDays'], true) => 'security',
            in_array($root, ['idServer', 'relayServer', 'publicKey', 'onlineWindow', 'rdgenUrl', 'clientUrlScheme', 'downloadsOnLogin', 'relayServers', 'requireDeviceApproval', 'autoApproveSignedIn', 'newDevicesIncomingOnly', 'defaultDeviceGroupId', 'serverAccessMode', 'serverIpMatch', 'registerAuthMode', 'relayTicketMode', 'webClientWebRtc', 'webClientPublicStun', 'webClientWebRtcRelayOnly', 'webClientIceServers', 'clearWebClientIceServers'], true) => 'server',
            default => null,
        };
    }

    public function restoreServerDefaults(): void
    {
        $this->authorizeConsole('setting', 'rw');
        $this->tab = 'server';
        $this->resetValidation();
        $this->saved = $this->serverDefaultsRestored = false;

        if (! $this->saveServerSettings(iceServers: '', writeGroup: true, restore: true)) {
            $this->addError('idServer', __('relays.id_conflict'));

            return;
        }

        $this->saved = $this->serverDefaultsRestored = true;
    }

    public function save(): void
    {
        $this->authorizeConsole('setting', 'rw');
        $this->saved = $this->serverDefaultsRestored = false;
        $actor = auth()->user();

        try {
            $this->validate([
                'idServer' => 'nullable|string|max:255',
                'relayServer' => 'nullable|string|max:255',
                'publicKey' => 'nullable|string|max:255',
                'onlineWindow' => 'required|integer|min:20|max:600',
                'rdgenUrl' => 'nullable|url:http,https|max:255',
                'clientUrlScheme' => 'nullable|string|max:64',
                ...($actor->consoleAllows('audit', 'rw') ? self::retentionRules() : []),
                'defaultDeviceGroupId' => 'required|integer|min:0',
                'serverAccessMode' => 'required|in:'.ServerLink::MODE_OPEN.','.ServerLink::MODE_APPROVED,
                'registerAuthMode' => 'required|in:'.implode(',', ServerLink::REGISTER_MODES),
                'relayTicketMode' => 'required|in:'.implode(',', RelayNodeManager::TICKET_MODES),
                'relayServers' => 'array',
                'relayServers.*.address' => 'nullable|string|max:255',
                'relayServers.*.geo' => 'nullable|string|max:64',
                ...($actor->is_admin ? [
                    'oidcDiscoveryUrl' => 'nullable|url:http,https|max:255',
                    'oidcPublicBaseUrl' => 'nullable|url:http,https|max:255',
                    'oidcClientId' => 'nullable|string|max:255',
                    'oidcClientSecret' => 'nullable|string|max:512',
                    'oidcScopes' => 'nullable|string|max:255',
                    'oidcButtonLabel' => 'nullable|string|max:64',
                    'oidcNewUserPolicy' => 'required|in:deny,pending,active',
                    'oidcDefaultGroupId' => 'nullable|integer|min:0',
                    'oidcAllowedDomains' => 'nullable|string|max:512',
                    'smtpHost' => 'nullable|string|max:255',
                    'smtpPort' => 'required|integer|min:1|max:65535',
                    'smtpEncryption' => 'required|in:starttls,ssl,none',
                    'smtpUsername' => 'nullable|string|max:255',
                    'smtpPassword' => 'nullable|string|max:512',
                    'smtpFromAddress' => 'nullable|email|max:255',
                    'smtpFromName' => 'nullable|string|max:64',
                    'smtpFooter' => 'nullable|string|max:500',
                    'appriseEndpoint' => 'nullable|url:http,https|max:2048',
                    'appriseMode' => 'required|in:config,urls',
                    'appriseConfigKey' => 'nullable|string|max:255',
                    'appriseUrls' => 'nullable|string|max:10000',
                ] : []),
                'emailTrustedDeviceDays' => 'required|integer|min:1|max:365',
                'appriseCooldownMinutes' => 'required|integer|min:0|max:1440',
                'appriseOfflineGraceMinutes' => 'required|integer|min:0|max:1440',
            ]);
        } catch (ValidationException $e) {
            $this->tab = self::tabForField((string) array_key_first($e->errors())) ?? $this->tab;

            throw $e;
        }

        $iceServers = IceServers::normalize($this->webClientIceServers);
        if ($iceServers === null) {
            $this->tab = 'server';
            $bad = IceServers::firstInvalid($this->webClientIceServers);
            $this->addError('webClientIceServers', $bad === null
                ? __('messages.ice_servers_too_many', ['max' => IceServers::MAX_ENTRIES])
                : __('messages.ice_server_invalid', ['entry' => '***']));

            return;
        }

        $replaceIceServers = $iceServers !== '' || $this->clearWebClientIceServers;
        if ($this->webClientWebRtcRelayOnly && ! IceServers::hasTurn($replaceIceServers ? $iceServers : IceServers::savedServers())) {
            $this->tab = 'server';
            $this->addError('webClientWebRtcRelayOnly', __('settings.webclient_relay_needs_turn'));

            return;
        }

        if (trim($this->clientUrlScheme) !== '' && ClientLink::normalize($this->clientUrlScheme) === '') {
            $this->tab = 'server';
            $this->addError('clientUrlScheme', __('messages.url_scheme_rule'));

            return;
        }

        $groupChanged = $this->defaultDeviceGroupId !== (DeviceEnrollment::defaultGroup()?->id ?? 0);
        if ($groupChanged && $this->defaultDeviceGroupId > 0 && (
            (! $actor->is_admin && ! in_array($this->defaultDeviceGroupId, $actor->accessibleDeviceGroupIds(), true))
            || ! DeviceGroup::query()->whereKey($this->defaultDeviceGroupId)->exists()
        )) {
            $this->tab = 'server';
            $this->addError('defaultDeviceGroupId', __('messages.group_gone'));

            return;
        }

        // Turning SSO on without the three fields needed to reach a provider
        // would hide the password form behind a door that doesn't open.
        if ($actor->is_admin && $this->oidcEnabled) {
            $missingSecret = $this->oidcClientSecret === '' && ! $this->oidcClientSecretSet;

            if ($this->oidcDiscoveryUrl === '' || $this->oidcClientId === '' || $missingSecret) {
                $this->tab = 'sso';
                $this->addError('oidcDiscoveryUrl', __('messages.sso_fields_required'));

                return;
            }
        }

        // Switching email on without somewhere to send from would silently
        // swallow every invitation and sign-in code.
        if ($actor->is_admin && $this->smtpEnabled && (trim($this->smtpHost) === '' || trim($this->smtpFromAddress) === '')) {
            $this->tab = 'email';
            $this->addError('smtpHost', __('messages.smtp_fields_required'));

            return;
        }

        $this->idServer = trim($this->idServer);
        if (! $this->saveServerSettings($replaceIceServers ? $iceServers : null, $groupChanged)) {
            $this->tab = 'server';
            $this->addError('idServer', __('relays.id_conflict'));

            return;
        }
        // A form may have been open when the migration ran. Never trust its old relay fields.
        if (! app(RelayPool::class)->migrated()) {
            $this->saveLegacyRelays();
        }
        if ($actor->consoleAllows('audit', 'rw')) {
            DB::transaction(function () {
                $settings = $this->retentionForm();
                Setting::put('log_retention_days', (string) $settings['days']);
                foreach (self::RETENTION_FIELDS as $tier => $_) {
                    $days = $settings[$tier];
                    Setting::put("log_retention_{$tier}_days", $days === null ? null : (string) $days);
                }
            });
            $this->prunePreview = null;
        }
        Setting::put('two_factor_required', $this->twoFactorRequired ? '1' : '0');
        Setting::put('two_factor_required_admins', $this->twoFactorRequiredAdmins ? '1' : '0');

        if ($actor->is_admin) {
            Setting::put('oidc_enabled', $this->oidcEnabled ? '1' : '0');
            Setting::put('oidc_discovery_url', rtrim(trim($this->oidcDiscoveryUrl), '/'));
            Setting::put('oidc_public_base_url', rtrim(trim($this->oidcPublicBaseUrl), '/'));
            Setting::put('oidc_client_id', trim($this->oidcClientId));
            Setting::put('oidc_scopes', trim($this->oidcScopes));
            Setting::put('oidc_button_label', trim($this->oidcButtonLabel));
            Setting::put('oidc_new_user_policy', $this->oidcNewUserPolicy);
            Setting::put('oidc_default_admin', $this->oidcDefaultAdmin ? '1' : '0');
            Setting::put('oidc_default_group_id', (string) $this->oidcDefaultGroupId);
            Setting::put('oidc_allowed_domains', trim($this->oidcAllowedDomains));
            Setting::put('oidc_require_verified_email', $this->oidcRequireVerifiedEmail ? '1' : '0');
            Setting::put('oidc_logout_enabled', $this->oidcLogoutEnabled ? '1' : '0');
            Setting::put('oidc_disable_local_login', $this->oidcDisableLocalLogin ? '1' : '0');

            // Blank means "leave the stored secret alone" — the field is never
            // populated with the real value, so a save from the UI must not wipe it.
            if ($this->oidcClientSecret !== '') {
                Setting::put('oidc_client_secret', Crypt::encryptString($this->oidcClientSecret));
                $this->oidcClientSecret = '';
                $this->oidcClientSecretSet = true;
            }
            app(OidcService::class)->forgetCaches();

            Setting::put('smtp_enabled', $this->smtpEnabled ? '1' : '0');
            Setting::put('smtp_host', trim($this->smtpHost));
            Setting::put('smtp_port', (string) $this->smtpPort);
            Setting::put('smtp_encryption', $this->smtpEncryption);
            Setting::put('smtp_username', trim($this->smtpUsername));
            Setting::put('smtp_skip_cert_check', $this->smtpSkipCertCheck ? '1' : '0');
            Setting::put('smtp_from_address', trim($this->smtpFromAddress));
            Setting::put('smtp_from_name', trim($this->smtpFromName));
            Setting::put('smtp_footer', trim($this->smtpFooter));

            Setting::put('apprise_enabled', $this->appriseEnabled ? '1' : '0');
            Setting::put('apprise_delivery_mode', $this->appriseMode);
            if ($this->appriseEndpoint !== '') {
                Setting::put('apprise_endpoint', Crypt::encryptString(trim($this->appriseEndpoint)));
                $this->appriseEndpoint = '';
                $this->appriseEndpointSet = true;
            }
            if ($this->appriseConfigKey !== '') {
                Setting::put('apprise_config_key', Crypt::encryptString(trim($this->appriseConfigKey)));
                $this->appriseConfigKey = '';
                $this->appriseConfigKeySet = true;
            }
            if ($this->appriseUrls !== '') {
                $urls = preg_split('/[\r\n]+/', trim($this->appriseUrls)) ?: [];
                Setting::put('apprise_urls', Crypt::encryptString(json_encode(array_values(array_filter(array_map('trim', $urls))))));
                $this->appriseUrls = '';
                $this->appriseUrlsSet = true;
            }

            // Blank means "leave the stored password alone" — same rule as the SSO
            // client secret above.
            if ($this->smtpPassword !== '') {
                Setting::put('smtp_password', Crypt::encryptString($this->smtpPassword));
                $this->smtpPassword = '';
                $this->smtpPasswordSet = true;
            }
        }

        Setting::put('email_trusted_device_days', (string) $this->emailTrustedDeviceDays);

        Setting::put('apprise_cooldown_minutes', (string) $this->appriseCooldownMinutes);
        Setting::put('apprise_offline_grace_minutes', (string) $this->appriseOfflineGraceMinutes);
        foreach (AppriseNotifications::EVENTS as $event => $_label) {
            $suffix = str_replace('.', '_', $event);
            Setting::put('apprise_event_'.$suffix, ! empty($this->appriseEvents[$suffix]) ? '1' : '0');
            if (! $actor->is_admin) {
                continue;
            }
            $scope = ($this->appriseScopes[$suffix] ?? 'all') === 'selected' ? 'selected' : 'all';
            Setting::put('apprise_scope_'.$suffix, $scope);
            Setting::put('apprise_scope_groups_'.$suffix, json_encode(array_values(array_unique(array_map('intval', $this->appriseScopeGroups[$suffix] ?? [])))));
            Setting::put('apprise_scope_devices_'.$suffix, json_encode(array_values(array_unique(array_map('intval', $this->appriseScopeDevices[$suffix] ?? [])))));
        }

        // Emailed sign-in codes can only be armed once email actually works —
        // otherwise the switch would demand a code nobody can ever receive.
        $canVerifyByEmail = app(MailSettings::class)->isEnabled();
        $this->emailLoginVerification = $this->emailLoginVerification && $canVerifyByEmail;
        Setting::put('email_login_verification', $this->emailLoginVerification ? '1' : '0');

        ConsoleAudit::record('settings.update', 'Updated server settings', 'settings', null);

        $this->saved = true;
    }

    private static function retentionLabels(): array
    {
        return [
            'sessions' => __('settings.log_retention_sessions_days'),
            'security' => __('settings.log_retention_security_days'),
            'audit' => __('settings.log_retention_audit_days'),
        ];
    }

    private static function retentionRules(): array
    {
        // FILTER_VALIDATE_INT alone also treats JSON true as a one-day window.
        $days = [static function ($field, $value, $fail) {
            if (! is_int($value) && ! is_string($value)) {
                $fail(__('validation.integer', ['attribute' => __("validation.attributes.{$field}")]));
            }
        }, 'integer', 'min:0', 'max:3650'];

        return ['logRetentionDays' => ['bail', 'required', ...$days]]
            + array_fill_keys(self::RETENTION_FIELDS, ['bail', 'nullable', ...$days]);
    }

    private function retentionForm(): array
    {
        $form = ['days' => (int) $this->logRetentionDays];
        foreach (self::RETENTION_FIELDS as $tier => $field) {
            $value = trim((string) $this->{$field});
            $form[$tier] = $value === '' ? null : (int) $value;
        }

        return $form;
    }

    /** An immediate cleanup never changes the scheduled policy. */
    public function pruneNow(): void
    {
        $this->authorizeConsole('setting', 'rw');
        $this->authorizeConsole('audit', 'rw');
        $this->pruneResult = '';
        $this->prunePreview = null;
        $this->validate(self::retentionRules());
        $form = $this->retentionForm();
        $windows = PruneLogs::windows($form);
        if (! array_filter($windows)) {
            $this->addError('logRetentionDays', __('settings.prune_disabled'));

            return;
        }
        $asOf = now()->startOfSecond();
        $this->prunePreview = [
            'days' => $form['days'],
            'requested' => $form,
            'scheduled' => PruneLogs::settings(),
            'asOf' => $asOf->toDateTimeString(),
            'tiers' => PruneLogs::preview($windows, $asOf),
        ];
    }

    public function cancelPrune(): void
    {
        $this->prunePreview = null;
    }

    public function confirmPrune(): void
    {
        $this->authorizeConsole('setting', 'rw');
        $this->authorizeConsole('audit', 'rw');
        $preview = $this->prunePreview;
        $this->prunePreview = null;
        $this->validate(self::retentionRules());
        $form = $this->retentionForm();
        if ($preview === null || $preview['requested'] !== $form || $preview['scheduled'] !== PruneLogs::settings()) {
            $this->addError('logRetentionDays', __('settings.preview_again'));

            return;
        }

        $windows = PruneLogs::windows($form);
        $asOf = Carbon::parse($preview['asOf']);
        if ($preview['tiers'] !== PruneLogs::preview($windows, $asOf)) {
            $this->addError('logRetentionDays', __('settings.preview_again'));

            return;
        }

        $counts = DB::transaction(function () use ($windows, $asOf, $preview) {
            $counts = PruneLogs::prune($windows, $asOf, $preview['tiers']);
            foreach ($counts as $tier => $deleted) {
                if ($deleted !== $preview['tiers'][$tier]['count']) {
                    throw ValidationException::withMessages(['logRetentionDays' => __('settings.preview_again')]);
                }
            }
            ConsoleAudit::record('logs.prune', sprintf(
                'Pruned %d logs as of %s (days: sessions %d, security %d, audit %d)',
                array_sum($counts), $preview['asOf'], $windows['sessions'], $windows['security'], $windows['audit']
            ), 'logs', null);

            return $counts;
        });

        $lines = [];
        foreach (self::retentionLabels() as $tier => $label) {
            $lines[] = __('settings.cleared_table', ['table' => $label, 'count' => $counts[$tier]]);
        }
        $lines[] = __('settings.cleared_total', ['count' => array_sum($counts)]);
        $this->pruneResult = implode("\n", $lines);
    }

    public function clearAllLogs(): void
    {
        $this->authorizeConsole('setting', 'rw');
        $this->authorizeConsole('audit', 'rw');

        $this->prunePreview = null;
        $this->resetValidation(array_keys(self::retentionRules()));
        $this->pruneResult = PruneLogs::clearAll();
        // The new audit entry must survive clearing console_audits.
        ConsoleAudit::record('logs.clear', 'Cleared all historical logs and retained ongoing sessions', 'logs', null);
    }

    /**
     * Probe the configured provider without saving, so an operator can prove
     * the URL and network path work before switching SSO on.
     */
    public function testOidc(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);

        $service = app(OidcService::class);

        if (! $service->isConfigured()) {
            $this->oidcTestOk = false;
            $this->oidcTestMessage = __('messages.sso_save_first');

            return;
        }

        $result = $service->test();
        $this->oidcTestOk = $result['ok'];
        $this->oidcTestMessage = $result['message'];
    }

    /**
     * Test the saved configuration without using unsaved form values.
     */
    public function sendTestEmail(): void
    {
        $this->authorizeConsole('setting', 'rw');
        abort_unless(auth()->user()?->is_admin, 403);

        $mail = app(MailSettings::class);

        if (! $mail->isConfigured()) {
            $this->smtpTestOk = false;
            $this->smtpTestMessage = __('messages.smtp_save_first');

            return;
        }

        $to = trim($this->smtpTestTo);

        if ($to === '' || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->smtpTestOk = false;
            $this->smtpTestMessage = __('messages.test_address_invalid');

            return;
        }

        $result = $mail->test($to);
        $this->smtpTestOk = $result['ok'];
        $this->smtpTestMessage = $result['message'];

        ConsoleAudit::record('settings.mail-test', 'Sent a test email to '.$to, 'settings', null);
    }

    public function createPresenceSnooze(): void
    {
        $this->authorizePresenceMaintenance();
        $this->validate([
            'presenceSnoozeTargetType' => 'required|in:device,group',
            'presenceSnoozeTargetId' => 'required|integer|min:1',
            'presenceSnoozeMinutes' => 'required|integer|min:15|max:10080',
        ]);

        $expiresAt = now()->addMinutes($this->presenceSnoozeMinutes);
        if ($this->presenceSnoozeTargetType === DevicePresenceSnooze::TARGET_DEVICE) {
            $target = Device::query()->approved()->findOrFail($this->presenceSnoozeTargetId);
            DevicePresenceSnooze::snoozeDevice($target, $expiresAt);
        } else {
            $target = DeviceGroup::query()->findOrFail($this->presenceSnoozeTargetId);
            DevicePresenceSnooze::snoozeGroup($target, $expiresAt);
        }

        ConsoleAudit::record('settings.presence-snooze', 'Snoozed device presence alerts until '.$expiresAt->toDateTimeString(), 'settings', null);
        $this->presenceSnoozeTargetId = 0;
    }

    public function clearPresenceSnooze(int $id): void
    {
        $this->authorizePresenceMaintenance();
        DevicePresenceSnooze::query()->whereKey($id)->delete();
        ConsoleAudit::record('settings.presence-snooze-clear', 'Cleared a device presence alert snooze', 'settings', null);
    }

    public function sendTestNotification(): void
    {
        $this->authorizeConsole('setting', 'rw');
        abort_unless(auth()->user()?->is_admin, 403);
        $delivery = app(AppriseNotifications::class)->test();
        $this->appriseTestOk = $delivery->status === NotificationDelivery::STATUS_SENT;
        $this->appriseTestMessage = $this->appriseTestOk
            ? __('messages.test_notification_sent')
            : ($delivery->error ?: __('messages.notification_failed'));
        ConsoleAudit::record('settings.notification-test', 'Sent an Apprise test notification', 'settings', null);
    }

    private function authorizePresenceMaintenance(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
    }

    /**
     * The device behind each listed delivery, keyed by delivery id, so the
     * row can name and link it (issue #53). The subject carries a RustDesk
     * id for device events and an alarm id for security alarms; logins have
     * no device. Deleted devices simply do not resolve.
     *
     * @param  Collection<int, NotificationDelivery>  $deliveries
     * @return Collection<int, Device>
     */
    private function deliveryDevices($deliveries)
    {
        $rustdeskIdFor = [];
        $alarmIds = [];
        foreach ($deliveries as $delivery) {
            $subject = (string) $delivery->subject;
            if (str_starts_with($subject, 'device:')) {
                $rustdeskIdFor[$delivery->id] = substr($subject, 7);
            } elseif (str_starts_with($subject, 'alarm:')) {
                $alarmIds[$delivery->id] = (int) substr($subject, 6);
            }
        }
        if ($alarmIds !== []) {
            $alarmDevice = AlarmLog::query()->whereIn('id', $alarmIds)->pluck('rustdesk_id', 'id');
            foreach ($alarmIds as $deliveryId => $alarmId) {
                if (isset($alarmDevice[$alarmId])) {
                    $rustdeskIdFor[$deliveryId] = $alarmDevice[$alarmId];
                }
            }
        }
        if ($rustdeskIdFor === []) {
            return collect();
        }
        $devices = Device::query()
            ->whereIn('rustdesk_id', array_unique($rustdeskIdFor))
            ->get(['id', 'rustdesk_id', 'alias', 'hostname'])
            ->keyBy('rustdesk_id');

        return collect($rustdeskIdFor)
            ->map(fn (string $rustdeskId) => $devices[$rustdeskId] ?? null)
            ->filter();
    }

    /**
     * Groups offered as the default for new devices: every group for an
     * administrator, otherwise only the ones the actor can see, plus the one
     * currently set so a save by a delegated manager cannot silently clear it.
     */
    private function selectableDefaultGroups(): Collection
    {
        $actor = auth()->user();
        $query = DeviceGroup::query()->orderBy('name');

        if (! $actor?->is_admin) {
            $visible = $actor?->accessibleDeviceGroupIds() ?? [];
            if ($current = DeviceEnrollment::defaultGroup()) {
                $visible[] = $current->id;
            }
            $query->whereIn('id', $visible);
        }

        return $query->get(['id', 'name']);
    }

    private function loadServerDefaults(): void
    {
        $this->reset(
            'idServer', 'webClientWebRtc', 'requireDeviceApproval', 'autoApproveSignedIn',
            'defaultDeviceGroupId', 'newDevicesIncomingOnly', 'registerAuthMode',
            'relayTicketMode', 'serverAccessMode', 'serverIpMatch',
        );
        $this->publicKey = Setting::server('public_key');
        $this->rdgenUrl = rtrim((string) config('idesk.rdgen_url'), '/');
        $this->displayClientScheme(ClientLink::DEFAULT);
        $this->webClientPublicStun = (bool) config('idesk.webclient_public_stun', true);
        $this->webClientWebRtcRelayOnly = (bool) config('idesk.webclient_webrtc_relay_only', false);
        $this->downloadsOnLogin = (bool) config('idesk.downloads_on_login');
        $this->onlineWindow = (int) (config('idesk.online_window') ?: 60);
    }

    /** Serialize ID-port changes with relay edits, including a concurrent enable of native WS. */
    private function saveServerSettings(?string $iceServers, bool $writeGroup, bool $restore = false): bool
    {
        return DB::transaction(function () use ($iceServers, $writeGroup, $restore) {
            $pool = app(RelayPool::class);
            $migrated = $pool->lock() > 0;
            if ($migrated) {
                $port = RelayNodeValidation::idPort($restore ? '' : $this->idServer);
                if (($restore || $port !== RelayNodeValidation::idPort()) && RelayNode::where('native_ws_enabled', true)
                    ->whereIn('advertise_port', [$port, $port - 1])->exists()) {
                    return false;
                }
            }

            if ($restore) {
                $this->loadServerDefaults();
            } elseif (Setting::bundledServerKey() === '') {
                Setting::put('public_key', trim($this->publicKey));
            }

            Setting::put('id_server', $this->idServer);
            $this->saveServerOptions($iceServers, $writeGroup);
            $this->saveServerPolicies($pool, $migrated, $restore);
            if ($restore) {
                ConsoleAudit::record('settings.update', 'Server settings restored to defaults', 'settings', null);
            }

            return true;
        });
    }

    private function saveServerOptions(?string $iceServers, bool $writeGroup): void
    {
        Setting::put('online_window', (string) $this->onlineWindow);
        Setting::put('rdgen_url', rtrim($this->rdgenUrl, '/'));
        // A blank legacy field keeps the existing handler when other settings are saved.
        if (! $this->originalClient || trim($this->clientUrlScheme) !== '') {
            $scheme = ClientLink::normalize($this->clientUrlScheme) ?: ClientLink::DEFAULT;
            Setting::put(ClientLink::SETTING, $scheme);
            $this->displayClientScheme($scheme);
        }
        Setting::put('downloads_on_login', $this->downloadsOnLogin ? '1' : '0');
        Setting::put('require_device_approval', $this->requireDeviceApproval ? '1' : '0');
        Setting::put(DeviceEnrollment::SETTING_AUTO_APPROVE, $this->autoApproveSignedIn ? '1' : '0');
        Setting::put(DeviceEnrollment::SETTING_NEW_INCOMING_ONLY, $this->newDevicesIncomingOnly ? '1' : '0');
        Setting::put(IceServers::SETTING_WEB_CLIENT, $this->webClientWebRtc ? '1' : '0');
        Setting::put(IceServers::SETTING_PUBLIC_STUN, $this->webClientPublicStun ? '1' : '0');
        Setting::put(IceServers::SETTING_RELAY_ONLY, $this->webClientWebRtcRelayOnly ? '1' : '0');
        if ($iceServers !== null) {
            Setting::put(IceServers::SETTING_WEB_CLIENT_SERVERS, $iceServers);
            $this->webClientIceServersSet = $iceServers !== '';
            $this->webClientIceServers = '';
            $this->clearWebClientIceServers = false;
        }
        if ($writeGroup) {
            Setting::put(DeviceEnrollment::SETTING_DEFAULT_GROUP, (string) $this->defaultDeviceGroupId);
        }
    }

    private function saveServerPolicies(RelayPool $pool, bool $migrated, bool $restore): void
    {
        $registrationChanged = $this->registerAuthMode !== ServerLink::registerAuthMode();
        $ticketsChanged = $this->relayTicketMode !== RelayNodeManager::ticketMode();
        $accessChanged = $this->serverAccessMode !== ServerLink::mode();
        $ipMatchChanged = $this->serverIpMatch !== ServerLink::ipMatch();

        if ($restore || $registrationChanged) {
            Setting::put('register_auth_mode', $this->registerAuthMode);
        }
        if ($restore || $ticketsChanged) {
            Setting::put('relay_ticket_mode', $this->relayTicketMode);
        }
        if ($restore || $accessChanged) {
            Setting::put('server_access_mode', $this->serverAccessMode);
        }
        if ($restore || $ipMatchChanged) {
            Setting::put('server_ip_match', $this->serverIpMatch ? '1' : '0');
        }

        if ($registrationChanged) {
            ConsoleAudit::record('settings.register-auth', 'Device registration set to '.$this->registerAuthMode, 'settings', null);
        }
        if ($ticketsChanged) {
            if ($migrated) {
                // A relay must ACK the new mode before it can rejoin the published pool.
                RelayNode::query()->whereIn('kind', ['embedded', 'managed'])
                    ->increment('config_version', 1, ['applied_version' => null]);
                $pool->bump();
            }
            ConsoleAudit::record('settings.relay-ticket', 'Relay tickets set to '.$this->relayTicketMode, 'settings', null);
        }
        if ($accessChanged) {
            ConsoleAudit::record('settings.server-access', 'Server access set to '.$this->serverAccessMode, 'settings', null);
        }
        if ($ipMatchChanged) {
            ConsoleAudit::record('settings.server-ip-match', 'Signed-out devices '.($this->serverIpMatch ? 'identified' : 'not identified').' by IP address', 'settings', null);
        }
    }

    private function saveLegacyRelays(): void
    {
        $this->relayServers = array_values(array_filter(array_map(fn ($r) => [
            'address' => trim((string) ($r['address'] ?? '')),
            'geo' => trim((string) ($r['geo'] ?? '')),
        ], $this->relayServers), fn ($r) => $r['address'] !== ''));
        Setting::put('relay_servers', json_encode($this->relayServers));

        // Do not pin the environment's fallback address just by saving another tab.
        $relayServer = trim($this->relayServer);
        Setting::put('relay_server', $relayServer === trim((string) config('idesk.relay_server')) ? '' : $relayServer);
        if (AdvertisedRelays::available()) {
            $relayService = app(AdvertisedRelays::class);
            $this->relaysLive = $relayService->apply() ? $relayService->addresses() : $relayService->live();
        }
    }

    private static function appUrlIsLocal(): bool
    {
        $host = strtolower(trim((string) parse_url((string) config('app.url'), PHP_URL_HOST), '[].'));

        return $host === '' || $host === 'localhost' || $host === '::1'
            || (str_starts_with($host, '127.') && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4));
    }

    public function render()
    {
        $isAdmin = (bool) auth()->user()?->is_admin;
        // Applies to URL hydration and subsequent Livewire tab changes alike.
        $tabs = ['server', 'client', 'security', 'notifications', 'maintenance'];
        if ($isAdmin) {
            array_push($tabs, 'sso', 'email', 'backups');
        }
        if (! in_array($this->tab, $tabs, true)) {
            $this->tab = 'server';
        }
        $pool = app(RelayPool::class);

        return view('livewire.settings-page', [
            'appUrlIsLocal' => self::appUrlIsLocal(),
            'retentionFields' => self::RETENTION_FIELDS,
            'retentionLabels' => self::retentionLabels(),
            'apiUrl' => rtrim(config('app.url'), '/'),
            'defaultIdServer' => trim((string) config('idesk.id_server')),
            'effectiveIdServer' => Setting::server('id_server'),
            'serverLink' => ServerLink::status(),
            // Older consoles stored these defaults when any settings tab was saved.
            // Show the operator what is active without silently rewriting either value.
            'legacyInstaller' => strtolower((string) parse_url(trim($this->rdgenUrl), PHP_URL_HOST)) === 'rdgen.crayoneater.org',
            'relayPool' => $pool->migrated() ? $pool->summary() : null,
            'relayLimitsAvailable' => ! $pool->migrated() && RelayLimits::available(),
            'bundledKey' => Setting::bundledServerKey() !== '',
            'userGroups' => $isAdmin ? UserGroup::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'oidcCallbackUrl' => route('login.oidc.callback'),
            // Sign-in from the RustDesk client returns here; the provider must
            // allow it as a redirect URI too (#124).
            'oidcClientCallbackUrl' => route('login.oidc.client-callback'),
            'mailEnabled' => app(MailSettings::class)->isEnabled(),
            'usersWithoutEmail' => $isAdmin ? LoginEmailVerification::usersWithoutEmail() : 0,
            'appriseEventLabels' => collect(AppriseNotifications::EVENTS)->map(fn ($label, $event) => AppriseNotifications::eventLabel($event))->all(),
            'appriseDeviceGroups' => $isAdmin ? DeviceGroup::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'deviceGroups' => $this->selectableDefaultGroups(),
            'appriseDevices' => $isAdmin ? Device::query()->approved()->orderByRaw("COALESCE(NULLIF(alias, ''), NULLIF(hostname, ''), rustdesk_id)")->get(['id', 'rustdesk_id', 'alias', 'hostname']) : collect(),
            'notificationDeliveries' => $deliveries = $isAdmin ? NotificationDelivery::query()->latest()->limit(10)->get() : collect(),
            'notificationDeliveryDevices' => $isAdmin ? $this->deliveryDevices($deliveries) : collect(),
            'presenceSnoozes' => $isAdmin ? DevicePresenceSnooze::query()->active()->orderBy('expires_at')->get() : collect(),
            'presenceSnoozeGroups' => $isAdmin ? DeviceGroup::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'presenceSnoozeDevices' => $isAdmin ? Device::query()->approved()->orderByRaw("COALESCE(NULLIF(alias, ''), NULLIF(hostname, ''), rustdesk_id)")->get(['id', 'rustdesk_id', 'alias', 'hostname']) : collect(),
        ]);
    }
}
