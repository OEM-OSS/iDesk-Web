@php
    $legacy = $selected->kind === 'legacy';
    $tabLabels = [
        'runtime' => __('relays.detail_runtime'),
        'config' => __('relays.detail_config'),
    ];
    if ($canAudit) {
        $tabLabels['events'] = __('relays.detail_events');
    }
    $detailId = 'relay-config-'.$selected->id;
    $cpu = $fresh($state, 'cpu_pct');
    $accepting = $fresh($state, 'accepting_new_pairs');
    $uptime = $fresh($state, 'uptime_ms');
    $runtimeMetrics = [
        'CPU' => $cpu === null ? '—' : number_format($cpu, 2).'%',
        'RSS' => $bytes($fresh($state, 'rss_bytes')),
        __('relays.uptime') => $uptime === null ? '—' : \Carbon\CarbonInterval::seconds(intdiv($uptime, 1000))->cascade()->forHumans(short: true, parts: 2),
        __('relays.process_bytes') => $bytes($fresh($state, 'forwarded_bytes_total')),
    ];
    $protocols = [
        __('relays.native_enabled') => $selected->native_enabled,
        __('relays.native_ws_enabled') => $selected->native_ws_enabled,
        __('relays.wss_probe_enabled') => $selected->wss_probe_enabled,
    ];
    $windowEnd = (intdiv(now()->timestamp, 300) + 1) * 300;
    $windowStart = $windowEnd - 86400;
@endphp
<section class="card rd-relay-detail" id="{{ $detailId }}" tabindex="-1" aria-labelledby="{{ $detailId }}-name"
         wire:key="relay-detail-{{ $selected->id }}-{{ (int) $canAudit }}"
         x-data="{ tab: 'runtime' }"
         x-init="$nextTick(() => { $el.focus({ preventScroll: true }); $el.scrollIntoView({ block: 'start' }) })">
    <div class="card-header d-flex align-items-center gap-2">
        <span class="rd-avatar rd-avatar-lg rd-tone-blue d-none d-sm-inline-flex"><i class="ri-server-line" aria-hidden="true"></i></span>
        <div class="min-width-0 flex-grow-1">
            <h5 class="card-title text-break" id="{{ $detailId }}-name">{{ $selected->name }} <small class="text-muted">#{{ $selected->id }}</small></h5>
            <div class="d-flex flex-wrap align-items-center gap-2 text-muted mt-1">
                <span class="rd-mono">{{ $selected->endpoint() }}</span>
                @if (auth()->user()?->consoleAllows('setting', 'rw'))
                    <span class="badge bg-secondary-subtle text-secondary text-wrap text-break">{{ __('common.version') }} {{ $selected->server_version ?: '—' }}</span>
                @endif
            </div>
        </div>
        <button type="button" class="rd-iconbtn flex-shrink-0" wire:click="details({{ $selected->id }})"
                aria-label="{{ __('common.close') }}" title="{{ __('common.close') }}">
            <i class="ri-close-line" aria-hidden="true"></i>
        </button>
    </div>

    <div class="nav nav-tabs nav-bordered rd-tabbar" role="tablist" aria-labelledby="{{ $detailId }}-name"
         x-on:keydown.right.prevent="($event.target.nextElementSibling || $el.firstElementChild).focus()"
         x-on:keydown.left.prevent="($event.target.previousElementSibling || $el.lastElementChild).focus()"
         x-on:keydown.home.prevent="$el.firstElementChild.focus()" x-on:keydown.end.prevent="$el.lastElementChild.focus()">
        @foreach ($tabLabels as $key => $label)
            <button type="button" class="nav-item nav-link text-nowrap px-2 px-sm-3" role="tab"
                    id="{{ $detailId }}-{{ $key }}-tab" aria-controls="{{ $detailId }}-{{ $key }}"
                    :class="{ active: tab === '{{ $key }}' }" :aria-selected="tab === '{{ $key }}'"
                    :tabindex="tab === '{{ $key }}' ? 0 : -1"
                    x-on:click="tab = '{{ $key }}'" x-on:focus="tab = '{{ $key }}'">{{ $label }}</button>
        @endforeach
    </div>

    <div class="card-body" x-show="tab === 'runtime'" id="{{ $detailId }}-runtime" role="tabpanel"
         aria-labelledby="{{ $detailId }}-runtime-tab" tabindex="0">
        <div class="rd-inset">
            <div class="row g-3">
                <div class="col-12 col-lg d-flex align-items-center justify-content-between d-lg-block">
                    <div class="text-muted small mb-lg-1">{{ __('relays.accepting') }}</div>
                    @if ($accepting === null)
                        —
                    @else
                        <span class="badge {{ $accepting ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary' }}">
                            <span class="rd-dot"></span>{{ $accepting ? __('common.enabled') : __('common.disabled') }}
                        </span>
                    @endif
                </div>
                @foreach ($runtimeMetrics as $label => $value)
                    <div class="col-6 col-lg">
                        <div class="text-muted small mb-1">{{ $label }}</div>
                        <strong>{{ $value }}</strong>
                    </div>
                @endforeach
            </div>
            <div class="border-top mt-3 pt-3">
                <div class="row g-2">
                    @foreach ($periods as $days => $label)
                        <div class="col-12 col-sm-4">
                            <div class="d-flex flex-wrap align-items-baseline gap-2">
                                <span class="text-muted small me-auto me-sm-0">{{ $label }}</span>
                                <strong>{{ $bytes($traffic[$selected->id][$days]['bytes'] ?? 0) }}</strong>
                                <span class="text-muted small">{{ __('relays.sessions', ['count' => $traffic[$selected->id][$days]['sessions'] ?? 0]) }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2 column-gap-3 align-items-center small text-muted mt-2">
            <span>{{ __('relays.last_sync') }} · {{ $selected->last_sync_at?->toDateTimeString() ?? '—' }}</span>
            <span>{{ __('relays.last_heartbeat') }} · {{ $state['received_at'] ? date('Y-m-d H:i:s', $state['received_at']) : '—' }}</span>
            <span class="badge {{ $selected->draining ? 'bg-warning-subtle text-warning' : 'bg-secondary-subtle text-secondary' }} text-wrap">{{ $drainLabels[$state['drain']] }}</span>
        </div>
        @if ($selected->last_error)
            <div role="alert" class="alert alert-danger text-break mt-3 mb-0">
                <i class="ri-error-warning-line me-1" aria-hidden="true"></i>{{ $selected->last_error }}
            </div>
        @endif

        <h6 class="card-title mt-4">{{ __('relays.trend') }}</h6>
        <div class="row g-3">
            @foreach (['avg_bps' => 'peak_bps', 'avg_pairs' => 'peak_pairs'] as $average => $peak)
                @php
                    $isRate = $average === 'avg_bps';
                    $label = $isRate ? __('relays.throughput_bps') : __('relays.active_pairs');
                    $points = collect($trend)->filter(static fn ($point) => isset($point[$average], $point[$peak])
                        && $point['time'] >= $windowStart && $point['time'] < $windowEnd);
                    $maximum = $points->max($peak) ?? 0;
                    $height = static fn ($value) => max(1, round(128 * $value / max(1, $maximum), 2));
                    $format = static fn ($value) => $isRate ? $rate($value) : number_format($value, 1);
                @endphp
                <div class="col-lg-6">
                    <div class="rd-inset h-100 {{ $isRate ? 'rd-tone-teal' : 'rd-tone-blue' }}">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <strong class="me-auto">{{ $label }}</strong>
                            @if ($points->isNotEmpty())
                                <span class="rd-legend-item"><span class="rd-legend-swatch"></span>{{ __('relays.average') }}</span>
                                <span class="rd-legend-item"><span class="rd-legend-swatch opacity-50"></span>{{ __('relays.peak') }}</span>
                            @endif
                        </div>
                        @if ($points->isEmpty())
                            <div class="rd-empty px-0 py-4">
                                <i class="ri-bar-chart-line fs-22 text-muted mb-2" aria-hidden="true"></i>
                                <p class="rd-empty-text">{{ __('relays.no_samples') }}</p>
                            </div>
                        @else
                            {{-- Keep all 288 slots on the time axis, including gaps in telemetry. --}}
                            <svg class="rd-relay-trend my-2" viewBox="0 0 1152 128" preserveAspectRatio="none" role="img" aria-label="{{ $label }}">
                                @foreach ([32, 64, 96] as $y)
                                    <line x1="0" x2="1152" y1="{{ $y }}" y2="{{ $y }}" stroke="currentColor"
                                          stroke-dasharray="4 4" stroke-opacity=".25" vector-effect="non-scaling-stroke" />
                                @endforeach
                                @foreach ($points as $point)
                                    @php
                                        $x = intdiv($point['time'] - $windowStart, 300) * 4;
                                        $high = $height($point[$peak]);
                                        $avg = $height($point[$average]);
                                    @endphp
                                    <g fill="currentColor">
                                        <title>{{ date('H:i', $point['time']) }} · {{ __('relays.average') }} {{ $format($point[$average]) }} · {{ __('relays.peak') }} {{ $format($point[$peak]) }}</title>
                                        <rect x="{{ $x }}" y="{{ 128 - $high }}" width="3.4" height="{{ $high }}" rx="1.5" opacity=".5" />
                                        <rect x="{{ $x }}" y="{{ 128 - $avg }}" width="3.4" height="{{ $avg }}" rx="1.5" />
                                    </g>
                                @endforeach
                            </svg>
                            <div class="d-flex justify-content-between flex-wrap gap-1 text-muted small">
                                <span>{{ date('H:i', $windowStart) }}</span>
                                <span>{{ __('relays.peak') }} {{ $format($maximum) }}</span>
                                <span>{{ date('H:i', $windowEnd) }}</span>
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
        <p class="form-text mb-0">{{ __('relays.trend_help') }}</p>
    </div>

    <div class="card-body" x-show="tab === 'config'" style="display: none" id="{{ $detailId }}-config" role="tabpanel"
         aria-labelledby="{{ $detailId }}-config-tab" tabindex="0">
        <div class="row g-3 gx-lg-5">
            <div class="col-lg-6">
                <dl class="rd-deflist">
                    <div class="rd-def"><dt>UID</dt><dd class="rd-mono rd-select-all">{{ $selected->node_uid }}</dd></div>
                    <div class="rd-def"><dt>{{ __('relays.public_endpoint') }}</dt><dd class="rd-mono">{{ $selected->endpoint() }}</dd></div>
                    @unless ($legacy)
                        <div class="rd-def"><dt>{{ __('relays.listen') }}</dt>
                            <dd class="rd-mono">{{ \App\Services\RelayAddress::format($selected->listen_host ?: '0.0.0.0', $selected->listen_port) }}</dd>
                        </div>
                    @endunless
                    <div class="rd-def"><dt>{{ __('relays.probe') }}</dt>
                        <dd class="rd-mono">{{ \App\Services\RelayAddress::format($selected->probe_host ?: $selected->advertise_host, $selected->probe_port ?: $selected->advertise_port) }}</dd>
                    </div>
                    @foreach ($protocols as $label => $enabled)
                        <div class="rd-def"><dt>{{ $label }}</dt>
                            <dd><span class="badge {{ $enabled ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary' }}">
                                {{ $enabled ? __('common.enabled') : __('common.disabled') }}
                            </span></dd>
                        </div>
                    @endforeach
                    <div class="rd-def"><dt>{{ __('relays.ws_url') }}</dt><dd class="rd-mono">{{ $selected->ws_url ?: '—' }}</dd></div>
                </dl>
            </div>
            <div class="col-lg-6">
                <dl class="rd-deflist">
                    @if ($legacy)
                        <div class="rd-def"><dt>{{ __('relays.legacy') }}</dt><dd>{{ __('relays.legacy_help') }}</dd></div>
                    @else
                        @php
                            $limits = \App\Services\RelayLimits::normalize($selected->limits ?? []);
                            $keyMatches = $fingerprint && $selected->key_fingerprint === $fingerprint;
                        @endphp
                        <div class="rd-def"><dt>{{ __('common.version') }}</dt>
                            <dd>{{ __('relays.versions', ['desired' => $selected->config_version, 'applied' => $selected->applied_version ?? '—']) }}</dd>
                        </div>
                        <div class="rd-def"><dt>{{ __('relays.capacity') }}</dt>
                            <dd>
                                {{ $selected->capacity_mbps ?? '—' }} Mbps · {{ $selected->capacity_pairs ?? '—' }} {{ __('relays.pairs') }}
                                <div class="small text-muted">{{ __('relays.thresholds', ['warn' => $selected->warn_pct, 'recover' => $selected->recover_pct]) }}</div>
                                @if ($selected->capacity_mbps !== null && $selected->capacity_mbps * 1_000_000 > $limits['total'] * 1_048_576)
                                    <div class="small text-warning">{{ __('relays.capacity_capped') }}</div>
                                @endif
                            </dd>
                        </div>
                        <div class="rd-def"><dt>{{ __('settings.relay_bandwidth') }}</dt><dd>{{ __('relays.rates', $limits) }}</dd></div>
                        <div class="rd-def"><dt>{{ __('settings.relay_slow_down') }}</dt>
                            <dd>
                                @if ($limits['slowDown'])
                                    {{ __('settings.relay_slow_after') }} {{ $limits['slowAfter'] }} {{ __('settings.relay_minutes') }}
                                    · {{ __('settings.relay_slow_above') }} {{ $limits['slowAbove'] }}%
                                    · {{ __('settings.relay_slow_to') }} {{ $limits['slowTo'] }} Mb/s
                                @else
                                    {{ __('common.disabled') }}
                                @endif
                            </dd>
                        </div>
                        <div class="rd-def"><dt>{{ __('relays.key') }}</dt>
                            <dd>
                                @if ($selected->key_fingerprint)
                                    <span class="badge {{ $keyMatches ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger' }} text-wrap">
                                        {{ $keyMatches ? __('relays.matches') : __('relays.mismatch') }}
                                    </span>
                                    <div class="rd-mono rd-select-all mt-1">{{ $selected->key_fingerprint }}</div>
                                @else
                                    —
                                @endif
                            </dd>
                        </div>
                        @if ($selected->credential && ! $selected->credential->revoked_at)
                            <div class="rd-def"><dt>{{ __('relays.token_prefix') }}</dt><dd class="rd-mono">{{ $selected->credential->token_prefix }}…</dd></div>
                        @endif
                    @endif
                    <div class="rd-def"><dt>{{ __('common.note') }}</dt><dd>{{ $selected->note ?: '—' }}</dd></div>
                </dl>
            </div>
        </div>
    </div>

    @if ($canAudit)
        @php
            $deliveryLabels = [
                'sent' => [__('relays.delivery_sent'), 'bg-success-subtle text-success'],
                'failed' => [__('relays.delivery_failed'), 'bg-danger-subtle text-danger'],
                'suppressed' => [__('relays.delivery_suppressed'), 'bg-warning-subtle text-warning'],
                'superseded' => [__('relays.delivery_superseded'), 'bg-secondary-subtle text-secondary'],
            ];
        @endphp
        <div class="card-body" x-show="tab === 'events'" style="display: none" id="{{ $detailId }}-events" role="tabpanel"
             aria-labelledby="{{ $detailId }}-events-tab" tabindex="0">
            <div class="row g-4">
                <div class="col-lg-7">
                    <h6 class="card-title mb-3">{{ __('relays.recent_events') }}</h6>
                    <ul class="rd-feed">
                        @forelse ($events as $event)
                            @php
                                $tone = match ($event->action) {
                                    'relay.offline', 'relay.heartbeat_timeout', 'relay.wss_down', 'relay.revoke', 'relay.delete' => 'bg-danger-subtle text-danger',
                                    'relay.high_load', 'relay.drain_started', 'relay.disable' => 'bg-warning-subtle text-warning',
                                    'relay.online', 'relay.heartbeat_recovered', 'relay.wss_recovered', 'relay.load_recovered', 'relay.drain_completed' => 'bg-success-subtle text-success',
                                    default => 'bg-primary-subtle text-primary',
                                };
                            @endphp
                            <li class="rd-feed-item">
                                <div class="min-width-0 w-100">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="badge {{ $tone }} text-wrap text-break">
                                            <span class="rd-dot"></span>{{ \App\Support\Label::get('audit_action', $event->action, $event->action) }}
                                        </span>
                                        <span class="small text-muted ms-auto">{{ $event->created_at?->toDateTimeString() }}</span>
                                    </div>
                                    <div class="mt-1 small text-break">{{ $event->summary }}</div>
                                </div>
                            </li>
                        @empty
                            <li class="text-muted small">{{ __('relays.no_events') }}</li>
                        @endforelse
                    </ul>
                </div>
                <div class="col-lg-5">
                    <h6 class="card-title mb-3">Apprise · {{ __('relays.deliveries') }}</h6>
                    <ul class="rd-feed">
                        @forelse ($deliveries as $delivery)
                            @php
                                [$label, $tone] = $deliveryLabels[$delivery->status] ?? [$delivery->status, 'bg-secondary-subtle text-secondary'];
                            @endphp
                            <li class="rd-feed-item">
                                <div class="min-width-0 w-100">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="badge {{ $tone }} text-wrap"><span class="rd-dot"></span>{{ $label }}</span>
                                        <span class="small text-muted ms-auto">{{ $delivery->created_at?->toDateTimeString() }}</span>
                                    </div>
                                    <div class="mt-1 small text-break">{{ \App\Services\AppriseNotifications::eventLabel($delivery->event) }}</div>
                                </div>
                            </li>
                        @empty
                            <li class="text-muted small">{{ __('settings.no_delivery_attempts_yet') }}</li>
                        @endforelse
                    </ul>
                </div>
            </div>
        </div>
    @endif
</section>
