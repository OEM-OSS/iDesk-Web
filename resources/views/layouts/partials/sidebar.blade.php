<div class="rd-sidebar" id="rd-sidebar">

    <a href="{{ route('overview') }}" class="rd-sidebar-logo">
        <span class="rd-logo-lg">
            <img src="{{ \App\Support\Asset::url('assets/images/idesk-logo-light.svg') }}" alt="iDesk" height="28" class="rd-wordmark-light"/>
            <img src="{{ \App\Support\Asset::url('assets/images/idesk-logo-dark.svg') }}" alt="iDesk" height="28" class="rd-wordmark-dark"/>
        </span>
        <span class="rd-logo-sm">
            <img src="{{ \App\Support\Asset::url('assets/images/idesk-sm.svg') }}" alt="iDesk" height="28"/>
        </span>
    </a>

    <button type="button" class="rd-sidebar-close" data-rd-dismiss="sidebar" aria-label="{{ __('nav.close_menu') }}">
        <i class="ri-close-fill" aria-hidden="true"></i>
    </button>

    <div class="rd-sidebar-scroll">

        @php
            // Delegated roles (PLAN D4). consoleAllows() returns true for
            // is_admin and, for a user with no role, for exactly the areas a
            // non-admin could always reach — so this sidebar renders
            // identically on an install with no roles defined.
            $u = auth()->user();
            $canDevices = $u?->consoleAllows('device');
            $canAddressBooks = $u?->consoleAllows('address_book');
            $canGroups = $u?->consoleAllows('group');
            $canUsers = $u?->consoleAllows('user');
            $canStrategies = $u?->consoleAllows('strategy');
            $canAudit = $u?->consoleAllows('audit');
            $canAuditManage = $u?->consoleAllows('audit', 'rw');
            $canSettings = $u?->consoleAllows('setting');
            $canRoles = $u?->is_admin;
        @endphp

        <ul class="rd-nav">

            <li class="rd-nav-item {{ request()->routeIs('overview') ? 'rd-current' : '' }}">
                <a href="{{ route('overview') }}" class="rd-nav-link {{ request()->routeIs('overview') ? 'active' : '' }}" title="{{ __('common.overview') }}">
                    <i class="ri-home-4-line" aria-hidden="true"></i>
                    <span class="rd-nav-label">{{ __('common.overview') }}</span>
                </a>
            </li>

            @if ($canDevices || $canAddressBooks || $canGroups || $canUsers || $canStrategies || $canRoles)
                <li class="rd-nav-title">{{ __('common.manage') }}</li>
            @endif

            @if ($canDevices)
                <li class="rd-nav-item {{ request()->routeIs('devices') ? 'rd-current' : '' }}">
                    <a href="{{ route('devices') }}" class="rd-nav-link {{ request()->routeIs('devices') ? 'active' : '' }}" title="{{ __('common.devices') }}">
                        <i class="ri-computer-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.devices') }}</span>
                    </a>
                </li>
            @endif

            @if ($canAddressBooks)
                <li class="rd-nav-item {{ request()->routeIs('address-books') ? 'rd-current' : '' }}">
                    <a href="{{ route('address-books') }}" class="rd-nav-link {{ request()->routeIs('address-books') ? 'active' : '' }}" title="{{ __('common.address_books') }}">
                        <i class="ri-contacts-book-2-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.address_books') }}</span>
                    </a>
                </li>
            @endif

            @if (config('idesk.native_webclient'))
                <li class="rd-nav-item">
                    <a href="{{ route('webclient') }}" target="idesk-webclient" rel="noopener" class="rd-nav-link" title="{{ __('common.web_client') }}">
                        <i class="ri-global-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.web_client') }}</span>
                    </a>
                </li>
            @elseif (config('idesk.webclient_url'))
                <li class="rd-nav-item">
                    <a href="{{ config('idesk.webclient_url') }}" target="_blank" rel="noopener" class="rd-nav-link" title="{{ __('common.web_client') }}">
                        <i class="ri-global-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.web_client') }}</span>
                    </a>
                </li>
            @endif

            @if ($canGroups)
                <li class="rd-nav-item {{ request()->routeIs('groups') ? 'rd-current' : '' }}">
                    <a href="{{ route('groups') }}" class="rd-nav-link {{ request()->routeIs('groups') ? 'active' : '' }}" title="{{ __('common.groups') }}">
                        <i class="ri-group-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.groups') }}</span>
                    </a>
                </li>
            @endif

            @if ($canUsers)
                <li class="rd-nav-item {{ request()->routeIs('users') ? 'rd-current' : '' }}">
                    <a href="{{ route('users') }}" class="rd-nav-link {{ request()->routeIs('users') ? 'active' : '' }}" title="{{ __('common.users') }}">
                        <i class="ri-user-settings-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.users') }}</span>
                    </a>
                </li>
            @endif

            {{-- Roles are super-admin only: a delegated admin who could edit
                 roles could grant themselves anything (PLAN D4). --}}
            @if ($canRoles)
                <li class="rd-nav-item {{ request()->routeIs('roles') ? 'rd-current' : '' }}">
                    <a href="{{ route('roles') }}" class="rd-nav-link {{ request()->routeIs('roles') ? 'active' : '' }}" title="{{ __('common.roles') }}">
                        <i class="ri-shield-user-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.roles') }}</span>
                    </a>
                </li>
            @endif

            @if ($canStrategies)
                <li class="rd-nav-item {{ request()->routeIs('strategies') ? 'rd-current' : '' }}">
                    <a href="{{ route('strategies') }}" class="rd-nav-link {{ request()->routeIs('strategies') ? 'active' : '' }}" title="{{ __('common.strategies') }}">
                        <i class="ri-shield-keyhole-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.strategies') }}</span>
                    </a>
                </li>
            @endif

            @if ($canAudit)
                <li class="rd-nav-title">{{ __('nav.monitor') }}</li>

                <li class="rd-nav-item {{ request()->routeIs('logs.*') ? 'rd-current' : '' }}">
                    <a data-bs-toggle="collapse" href="#sidebarLogs" aria-expanded="{{ request()->routeIs('logs.*') ? 'true' : 'false' }}" aria-controls="sidebarLogs" class="rd-nav-link" title="{{ __('common.logs') }}">
                        <i class="ri-file-list-3-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.logs') }}</span>
                        <span class="rd-nav-arrow" aria-hidden="true"></span>
                    </a>
                    <div class="collapse {{ request()->routeIs('logs.*') ? 'show' : '' }}" id="sidebarLogs">
                        <ul class="rd-nav-sub">
                            <li class="{{ request()->routeIs('logs.connections') ? 'rd-current' : '' }}"><a href="{{ route('logs.connections') }}">{{ __('common.connections') }}</a></li>
                            <li class="{{ request()->routeIs('logs.connection-report') ? 'rd-current' : '' }}"><a href="{{ route('logs.connection-report') }}">{{ __('report.title') }}</a></li>
                            <li class="{{ request()->routeIs('logs.file-transfers') ? 'rd-current' : '' }}"><a href="{{ route('logs.file-transfers') }}">{{ __('nav.file_transfers') }}</a></li>
                            <li class="{{ request()->routeIs('logs.alarms') ? 'rd-current' : '' }}"><a href="{{ route('logs.alarms') }}">{{ __('common.alarms') }}</a></li>
                            @if ($canAuditManage)
                                <li class="{{ request()->routeIs('logs.logins') ? 'rd-current' : '' }}"><a href="{{ route('logs.logins') }}">{{ __('nav.logins') }}</a></li>
                                <li class="{{ request()->routeIs('logs.console') ? 'rd-current' : '' }}"><a href="{{ route('logs.console') }}">{{ __('common.console') }}</a></li>
                            @endif
                        </ul>
                    </div>
                </li>
            @endif

            @if ($canSettings)
                <li class="rd-nav-title">{{ __('common.system') }}</li>

                <li class="rd-nav-item {{ request()->routeIs('settings') ? 'rd-current' : '' }}">
                    <a href="{{ route('settings') }}" class="rd-nav-link {{ request()->routeIs('settings') ? 'active' : '' }}" title="{{ __('common.settings') }}">
                        <i class="ri-settings-3-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.settings') }}</span>
                    </a>
                </li>

                <li class="rd-nav-item {{ request()->routeIs('relay-nodes') ? 'rd-current' : '' }}">
                    <a href="{{ route('relay-nodes') }}" class="rd-nav-link {{ request()->routeIs('relay-nodes') ? 'active' : '' }}" title="{{ __('relays.title') }}">
                        <i class="ri-router-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('relays.title') }}</span>
                    </a>
                </li>

                <li class="rd-nav-item {{ request()->routeIs('diagnostics*') ? 'rd-current' : '' }}">
                    <a href="{{ route('diagnostics') }}" class="rd-nav-link {{ request()->routeIs('diagnostics*') ? 'active' : '' }}" title="{{ __('nav.diagnostics') }}">
                        <i class="ri-pulse-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('nav.diagnostics') }}</span>
                    </a>
                </li>

                <li class="rd-nav-item {{ request()->routeIs('client-downloads') ? 'rd-current' : '' }}">
                    <a href="{{ route('client-downloads') }}" class="rd-nav-link {{ request()->routeIs('client-downloads') ? 'active' : '' }}" title="{{ __('common.client_downloads') }}">
                        <i class="ri-download-cloud-line" aria-hidden="true"></i>
                        <span class="rd-nav-label">{{ __('common.client_downloads') }}</span>
                    </a>
                </li>

                @php
                    $rdgenUrl = \App\Models\Setting::get('rdgen_url', config('idesk.rdgen_url'));
                @endphp
                @if (is_string($rdgenUrl) && preg_match('~^https?://~i', $rdgenUrl) === 1)
                    <li class="rd-nav-item">
                        <a href="{{ $rdgenUrl }}" target="_blank" rel="noopener" class="rd-nav-link" title="{{ __('common.build_installers') }}">
                            <i class="ri-install-line" aria-hidden="true"></i>
                            <span class="rd-nav-label">{{ __('common.build_installers') }}</span>
                        </a>
                    </li>
                @endif
            @endif
        </ul>

    </div>

    @if ($u?->consoleAllows('setting', 'rw'))
        <div class="rd-sidebar-foot">
            @php
                $rdUpgrade = \App\Support\UpdateChecker::upgradeAvailable();
                // The console has no health probe of its own, so the status line
                // reports the one signal that is real, the release check, and
                // says so rather than claiming anything about the servers.
                $rdChecked = \App\Support\UpdateChecker::latestVersion() !== null;
            @endphp
            <div class="rd-sidebar-version">
                <button type="button" class="rd-sidebar-version-num" data-bs-toggle="modal" data-bs-target="#rd-about"
                        title="{{ __('nav.about_cortendesk') }}">{{ \App\Support\BuildInfo::label() }}</button>
                {{-- With the update check off there is nothing to report. With an
                     upgrade out, the badge says it. --}}
                @if (\App\Support\UpdateChecker::enabled() && ! $rdUpgrade)
                    <button type="button" class="rd-sidebar-status {{ $rdChecked ? 'rd-sidebar-status-ok' : 'rd-sidebar-status-unknown' }}"
                            data-bs-toggle="modal" data-bs-target="#rd-about"
                            title="{{ __('nav.release_check') }}">
                        @if ($rdChecked)
                            <i class="ri-check-line"></i>{{ __('nav.up_to_date') }}
                        @else
                            <i class="rd-dot rd-dot-lg"></i>{{ __('nav.release_check_unavailable') }}
                        @endif
                    </button>
                @endif
                @if ($rdUpgrade)
                    <span class="rd-shell-badge">{{ __('nav.latest_release', ['version' => $rdUpgrade]) }}</span>
                @endif
            </div>
        </div>
    @endif
</div>
<div class="rd-sidebar-backdrop" data-rd-dismiss="sidebar" aria-hidden="true"></div>
