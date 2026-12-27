<div class="card" x-data="{
        timer: null,
        busy: false,
        init() { this.timer = setInterval(() => this.poll(), 10000) },
        destroy() { clearInterval(this.timer) },
        async poll() {
            if (document.hidden || this.busy || !this.$el.isConnected) return
            this.busy = true
            try { await this.$wire.$refresh() } finally { this.busy = false }
        }
    }" x-on:visibilitychange.document="poll()">
    @php
        $bytes = static function ($value) {
            if ($value === null) return '—';
            $size = (float) $value;
            $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'];
            for ($i = 0; $size >= 1024 && $i < 6; $i++) $size /= 1024;
            return number_format($size, $i ? 2 : 0).' '.$units[$i];
        };
        $rate = static fn ($bps) => is_null($bps) ? '—' : number_format($bps / 1000000, 2).' Mbps';
        $fresh = static fn ($state, $key) => $state['heartbeat'] === 'fresh' ? ($state[$key] ?? null) : null;
        $periods = [1 => __('relays.today'), 7 => __('relays.week'), 30 => __('relays.month')];
        $poolLabels = [
            'healthy' => __('relays.healthy'),
            'degraded' => __('relays.degraded'),
            'unavailable' => __('relays.unavailable'),
            'unknown' => __('relays.unknown'),
            'empty' => __('relays.empty'),
        ];
        $metricLabels = [
            'active_pairs' => __('relays.active_pairs'),
            'waiting_pairs' => __('relays.waiting_pairs'),
            'throughput_bps' => __('relays.throughput_bps'),
        ];
        $drainLabels = [
            'off' => __('relays.drain_off'),
            'pending' => __('relays.drain_pending'),
            'drained' => __('relays.drain_drained'),
            'unknown' => __('relays.drain_unknown'),
            'legacy' => __('relays.drain_legacy'),
        ];
        $heartbeatLabels = [
            'fresh' => __('relays.heartbeat_fresh'),
            'delayed' => __('relays.heartbeat_delayed'),
            'timeout' => __('relays.heartbeat_timeout'),
            'unknown' => __('relays.heartbeat_unknown'),
            'unsupported' => __('relays.heartbeat_unsupported'),
        ];
        $wssLabels = [
            'ok' => __('relays.wss_ok'),
            'down' => __('relays.wss_down'),
            'unknown' => __('relays.wss_unknown'),
            'disabled' => __('relays.wss_disabled'),
        ];
        $bandLabels = [
            'normal' => __('relays.band_normal'),
            'high' => __('relays.band_high'),
            'saturated' => __('relays.band_saturated'),
            'unknown' => __('relays.band_unknown'),
            'unconfigured' => __('relays.band_unconfigured'),
        ];
    @endphp
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <h5 class="mb-0">{{ __('relays.monitor') }}</h5>
            @if ($managed)
                <div class="text-muted">
                    {{ $poolLabels[$summary['status']] }} · {{ __('relays.active_count', ['count' => $summary['active'], 'published' => $summary['published']]) }}
                    · {{ __('relays.pool_version') }} <code>{{ $summary['version'] }}</code>
                    @if ($summary['legacy_hbbs'])
                        <span class="text-warning">{{ __('relays.unmanaged') }}</span>
                    @elseif ($summary['applied_version'] === $summary['version'])
                        <span class="text-success">{{ __('relays.confirmed') }}</span>
                    @else
                        <span class="text-warning">{{ __('relays.waiting') }}</span>
                    @endif
                </div>
            @endif
        </div>
        @if ($summary['probe_degraded'])
            <div role="status" class="alert alert-warning">{{ __('relays.probe_degraded') }}</div>
        @endif
        <div class="row g-3">
            @foreach ($metricLabels as $metric => $label)
                <div class="col-6 col-lg-2">
                    <div class="text-muted">{{ $label }}</div>
                    <strong class="fs-16">{{ $metric === 'throughput_bps' ? $rate($summary[$metric]) : ($summary[$metric] ?? '—') }}</strong>
                </div>
            @endforeach
            @foreach ($periods as $days => $label)
                <div class="col-6 col-lg-2">
                    <div class="text-muted">{{ $label }}</div>
                    <strong class="fs-16">{{ $bytes($traffic['all'][$days]['bytes'] ?? null) }}</strong>
                </div>
            @endforeach
        </div>
        <div class="d-flex gap-3 flex-wrap mt-3">
            <span class="text-muted">{{ __('relays.samples', ['count' => $summary['sampled_nodes']]) }}</span>
            <span>{{ __('relays.draining') }} <strong>{{ $summary['draining'] }}</strong></span>
            <span @class(['text-warning' => $summary['high_load']])>{{ __('relays.band_high') }} <strong>{{ $summary['high_load'] }}</strong></span>
            <span @class(['text-danger' => $summary['heartbeat_timeout']])>{{ __('relays.heartbeat_timeout') }} <strong>{{ $summary['heartbeat_timeout'] }}</strong></span>
            @if ($managed)
                <span>{{ __('relays.web_default') }} · {{ $summary['web_available'] ? __('relays.web_ready') : __('relays.web_unavailable') }}</span>
            @endif
        </div>
        @if ($nodes->isNotEmpty())
            <div class="table-responsive mt-3">
                <table class="table table-hover align-middle text-nowrap mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>{{ __('relays.node') }}</th>
                            <th>{{ __('relays.heartbeat') }} · TCP</th>
                            <th>WSS</th>
                            <th>{{ __('relays.active_pairs') }} / {{ __('relays.waiting_pairs') }}</th>
                            <th>{{ __('relays.throughput_bps') }}</th>
                            <th>{{ __('relays.load') }}</th>
                            <th>{{ __('relays.weight') }}</th>
                            <th>{{ __('relays.today') }}</th>
                            <th><span class="visually-hidden">{{ __('common.view_details') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($nodes as $node)
                            @php
                                $state = $statuses[$node->id];
                                $probe = $state['tcp'];
                                $beat = $state['heartbeat'];
                                $synced = $node->applied_version === $node->config_version && $fingerprint
                                    && $node->key_fingerprint === $fingerprint && ! $node->last_error;
                                $waiting = $node->kind !== 'legacy' && ! $node->registered_at;
                            @endphp
                            <tr wire:key="relay-state-{{ $node->id }}" @class(['table-active' => $selectedId === $node->id])>
                                <td>
                                    <a href="#relay-config-{{ $node->id }}">{{ $node->name }} · #{{ $node->id }}</a>
                                    @if ($node->kind !== 'legacy')
                                        <div class="small text-muted">{{ $waiting ? __('relays.pending') : ($synced ? __('relays.synced') : __('relays.not_synced')) }}</div>
                                    @endif
                                    @unless ($node->enabled)<div class="small">{{ __('common.disabled') }}</div>@endunless
                                    @if ($node->draining)<div class="text-warning">{{ $drainLabels[$state['drain']] }}</div>@endif
                                </td>
                                <td>
                                    <span @class(['text-success' => $beat === 'fresh', 'text-danger' => $beat === 'timeout', 'text-warning' => $beat === 'delayed'])>{{ $heartbeatLabels[$beat] }}</span>
                                    <div class="small {{ $probe === '1' ? 'text-success' : ($probe === '0' ? 'text-danger' : 'text-muted') }}">
                                        {{ $probe === '1' ? __('relays.reachable') : ($probe === '0' ? __('relays.unreachable') : __('relays.unprobed')) }}
                                    </div>
                                </td>
                                <td @class(['text-danger' => $state['wss'] === 'down'])>{{ $wssLabels[$state['wss']] }}</td>
                                <td>{{ $fresh($state, 'active_pairs') ?? '—' }} / {{ $fresh($state, 'waiting_pairs') ?? '—' }}</td>
                                <td>{{ $rate($fresh($state, 'throughput_bps')) }}</td>
                                <td @class(['text-warning' => in_array($state['load_band'], ['high', 'saturated'], true)])>
                                    @if (isset($state['load_pct'])){{ round($state['load_pct']) }}% · @endif{{ $bandLabels[$state['load_band']] }}
                                </td>
                                <td>{{ $managed && $probe === '1' && $node->native_enabled && ! $node->draining ? $state['weight'] : '—' }}</td>
                                <td>{{ $bytes($traffic[$node->id][1]['bytes'] ?? 0) }}</td>
                                <td>
                                    <button type="button" class="btn btn-sm btn-light" wire:click="details({{ $node->id }})" aria-expanded="{{ $selectedId === $node->id ? 'true' : 'false' }}">
                                        {{ __($selectedId === $node->id ? 'common.close' : 'common.view_details') }}
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if ($selected)
            @include('relay-nodes.monitor-detail', ['state' => $statuses[$selected->id]])
        @endif
        @if (($traffic[0][30]['sessions'] ?? 0) > 0)
            <div class="small mt-2">{{ __('relays.unattributed') }} · {{ __('relays.month') }} {{ $bytes($traffic[0][30]['bytes']) }}</div>
        @endif
        <p class="form-text mb-0">{{ __('relays.probe_help') }} {{ __('relays.traffic_help', ['timezone' => config('app.timezone')]) }}</p>
    </div>
</div>
