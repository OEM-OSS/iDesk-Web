<div class="rd-relay" x-data="{
        filter: 'all',
        timer: null,
        busy: false,
        init() { this.timer = setInterval(() => this.poll(), 10000) },
        destroy() { clearInterval(this.timer) },
        async poll() {
            if (document.hidden || this.busy || !this.$el.isConnected || this.$el.querySelector('.dropdown-menu.show')) return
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
        $scheduling = $summary['scheduling'];
        $filters = [
            'all' => ['blue', __('common.all')],
            'normal' => ['green', __('relays.band_normal')],
            'busy' => ['amber', __('relays.band_high')],
            'attention' => ['red', __('relays.attention')],
            'draining' => ['purple', __('relays.draining')],
            'disabled' => ['muted', __('common.disabled')],
        ];
    @endphp

    @if ($summary['legacy_hbbs'])
        <div class="alert alert-warning" role="alert">{{ __('relays.legacy_hbbs') }}</div>
    @endif
    @if ($summary['probe_degraded'])
        <div class="alert alert-warning" role="status">{{ __('relays.probe_degraded') }}</div>
    @endif

    @include('relay-nodes.summary')

    <div class="card">
        <div class="rd-toolbar">
            @if ($nodes->isNotEmpty())
                <div class="rd-chiprow" role="group" aria-label="{{ __('relays.filter_page') }}">
                    @if ($summary['configured'] > $nodes->count())
                        <span class="small text-muted">{{ __('relays.filter_page') }}</span>
                    @endif
                    @foreach ($filters as $key => [$tone, $label])
                        <button type="button" class="rd-chip rd-chip-btn rd-tone-{{ $tone }}"
                                :class="{ 'rd-chip-active': filter === '{{ $key }}' }"
                                :aria-pressed="filter === '{{ $key }}'" x-on:click="filter = '{{ $key }}'">
                            <span class="rd-chip-label">{{ $label }}</span>
                            <span class="rd-chip-value">{{ $key === 'all' ? $nodes->count() : ($counts[$key] ?? 0) }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
            <div class="rd-toolbar-actions">
                <button type="button" class="btn btn-light" wire:click="$parent.refreshNodes()" title="{{ __('relays.refresh') }}" aria-label="{{ __('relays.refresh') }}">
                    <i class="ri-refresh-line"></i>
                </button>
                @if ($canManage)
                    <button type="button" class="btn btn-light" wire:click="$parent.newNode(true)">{{ __('relays.add_legacy') }}</button>
                    <button type="button" class="btn btn-primary" wire:click="$parent.newNode()">
                        <i class="ri-add-line me-1"></i>{{ __('relays.add') }}
                    </button>
                @endif
            </div>
            @if ($managed)
                <div class="d-flex align-items-center flex-wrap gap-2 w-100">
                    <span class="badge {{ $scheduling ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary' }}">
                        <i class="rd-dot"></i>{{ __('relays.scheduling') }} · {{ $scheduling ? __('common.enabled') : __('common.disabled') }}
                    </span>
                    @if ($canManage)
                        <button type="button" class="btn btn-link p-0" wire:click="$parent.scheduling({{ $scheduling ? 'false' : 'true' }})"
                                wire:loading.attr="disabled" wire:confirm="{{ __('relays.schedule_confirm') }}">
                            {{ $scheduling ? __('relays.disable') : __('relays.enable') }}
                        </button>
                    @endif
                    <small class="text-muted">{{ __('relays.schedule_help') }}</small>
                </div>
            @endif
        </div>

        @if ($nodes->isEmpty())
            <div class="rd-empty">
                <span class="rd-empty-icon"><i class="ri-server-line"></i></span>
                <div class="rd-empty-title">{{ __('relays.no_nodes') }}</div>
            </div>
        @else
            <div class="table-responsive d-none d-md-block">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ __('relays.node') }}</th>
                            <th>{{ __('relays.links') }}</th>
                            <th>{{ __('relays.pairs_rate') }}</th>
                            <th>{{ __('relays.load') }} / {{ __('relays.weight') }}</th>
                            <th class="text-end">{{ __('relays.today') }}</th>
                            <th><span class="visually-hidden">{{ __('relays.more') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($nodes as $node)
                            @php
                                $state = $statuses[$node->id];
                            @endphp
                            <tr wire:key="relay-row-{{ $node->id }}-{{ $state['filter'] }}" @class(['table-active' => $selectedId === $node->id])
                                x-show="filter === 'all' || filter === '{{ $state['filter'] }}'">
                                <td>@include('relay-nodes.identity')</td>
                                <td>@include('relay-nodes.health')</td>
                                <td class="text-nowrap">
                                    <div title="{{ __('relays.active_pairs') }} / {{ __('relays.waiting_pairs') }}">
                                        <strong>{{ $fresh($state, 'active_pairs') ?? '—' }}</strong> / {{ $fresh($state, 'waiting_pairs') ?? '—' }}
                                    </div>
                                    <small class="text-muted">{{ $rate($fresh($state, 'throughput_bps')) }}</small>
                                </td>
                                <td>@include('relay-nodes.load')</td>
                                <td class="text-end text-nowrap">{{ $bytes($traffic[$node->id][1]['bytes'] ?? 0) }}</td>
                                <td>@include('relay-nodes.actions')</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="d-md-none rd-cardlist">
                @foreach ($nodes as $node)
                    @php
                        $state = $statuses[$node->id];
                    @endphp
                    <div class="rd-mini" wire:key="relay-mini-{{ $node->id }}-{{ $state['filter'] }}"
                         x-show="filter === 'all' || filter === '{{ $state['filter'] }}'">
                        <div class="rd-mini-head">@include('relay-nodes.identity')</div>
                        <div class="my-2">@include('relay-nodes.health')</div>
                        <div class="d-flex justify-content-between gap-2 flex-wrap">
                            <div>
                                <div class="rd-mini-sub">{{ __('relays.active_pairs') }} / {{ __('relays.waiting_pairs') }}</div>
                                <strong>{{ $fresh($state, 'active_pairs') ?? '—' }} / {{ $fresh($state, 'waiting_pairs') ?? '—' }}</strong>
                                <div class="rd-mini-sub">{{ $rate($fresh($state, 'throughput_bps')) }}</div>
                            </div>
                            @include('relay-nodes.load')
                        </div>
                        <div class="rd-mini-foot">
                            <div>
                                <div class="rd-mini-sub">{{ __('relays.today') }}</div>
                                <strong>{{ $bytes($traffic[$node->id][1]['bytes'] ?? 0) }}</strong>
                            </div>
                            @include('relay-nodes.actions')
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="rd-empty" x-cloak wire:key="relay-filters-{{ $counts->keys()->implode('-') }}"
                 x-show="filter !== 'all' && ! (@js($counts->keys()->all())).includes(filter)">
                <div class="rd-empty-title">{{ __('relays.no_results') }}</div>
                <button type="button" class="btn btn-light btn-sm" x-on:click="filter = 'all'">{{ __('common.clear_filters') }}</button>
            </div>
        @endif

        <div class="card-footer small text-muted">
            @if (($traffic[0][30]['sessions'] ?? 0) > 0)
                <div>{{ __('relays.unattributed') }} · {{ __('relays.month') }} {{ $bytes($traffic[0][30]['bytes']) }}</div>
            @endif
            <div>{{ __('relays.automatic') }} {{ __('relays.probe_help') }}</div>
            <div>{{ __('relays.traffic_help', ['timezone' => config('app.timezone')]) }}</div>
        </div>
    </div>

    @if ($selected)
        @include('relay-nodes.monitor-detail', ['state' => $statuses[$selected->id]])
    @endif
</div>
