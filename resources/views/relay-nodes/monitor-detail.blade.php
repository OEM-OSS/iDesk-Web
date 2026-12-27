<section class="border rounded p-3 mt-3" wire:key="relay-detail-{{ $selected->id }}">
    @php
        $cpu = $fresh($state, 'cpu_pct');
        $accepting = $fresh($state, 'accepting_new_pairs');
        $uptime = $fresh($state, 'uptime_ms');
        $windowEnd = (intdiv(now()->timestamp, 300) + 1) * 300;
        $windowStart = $windowEnd - 86400;
    @endphp
    <h6 class="text-break">{{ $selected->name }} · {{ $selected->endpoint() }} · {{ $selected->server_version ?: '—' }}</h6>
    <div class="text-muted mb-2">
        @if ($selected->kind !== 'legacy')
            {{ __('relays.capacity') }} · {{ $selected->capacity_mbps ?? '—' }} Mbps · {{ $selected->capacity_pairs ?? '—' }} {{ __('relays.pairs') }}
            · {{ __('relays.thresholds', ['warn' => $selected->warn_pct, 'recover' => $selected->recover_pct]) }} ·
        @endif
        {{ $drainLabels[$state['drain']] }}
    </div>
    <div class="row g-3">
        <div class="col-md-6 col-lg-4">
            <div>{{ __('relays.versions', ['desired' => $selected->config_version, 'applied' => $selected->applied_version ?? '—']) }}</div>
            <div>{{ __('relays.last_sync') }} · {{ $selected->last_sync_at?->toDateTimeString() ?? '—' }}</div>
            <div>{{ __('relays.last_heartbeat') }} · {{ $state['received_at'] ? date('Y-m-d H:i:s', $state['received_at']) : '—' }}</div>
            @if ($selected->last_error)<div class="text-danger text-break">{{ $selected->last_error }}</div>@endif
        </div>
        <div class="col-md-6 col-lg-4">
            <div>{{ __('relays.accepting') }} · {{ is_null($accepting) ? '—' : __($accepting ? 'common.enabled' : 'common.disabled') }}</div>
            <div>CPU · {{ is_null($cpu) ? '—' : number_format($cpu, 2).'%' }} · RSS {{ $bytes($fresh($state, 'rss_bytes')) }}</div>
            <div>{{ __('relays.uptime') }} · {{ is_null($uptime) ? '—' : number_format(intdiv($uptime, 1000)).' s' }}</div>
            <div>{{ __('relays.process_bytes') }} · {{ $bytes($fresh($state, 'forwarded_bytes_total')) }}</div>
        </div>
        <div class="col-lg-4">
            @foreach ($periods as $days => $label)
                <div>{{ $label }} · {{ $bytes($traffic[$selected->id][$days]['bytes'] ?? 0) }}
                    · {{ __('relays.sessions', ['count' => $traffic[$selected->id][$days]['sessions'] ?? 0]) }}</div>
            @endforeach
        </div>
    </div>
    <h6 class="mt-3">{{ __('relays.trend') }}</h6>
    <div class="row g-3">
        @foreach (['avg_bps' => 'peak_bps', 'avg_pairs' => 'peak_pairs'] as $average => $peak)
            @php
                $isRate = $average === 'avg_bps';
                $label = $isRate ? __('relays.throughput_bps') : __('relays.active_pairs');
                $points = collect($trend)->filter(static fn ($p) => isset($p[$average]) && $p['time'] >= $windowStart && $p['time'] < $windowEnd);
                $maximum = max(1, $points->max($peak) ?? 0);
                $format = static fn ($v) => $isRate ? $rate($v) : number_format($v, 1);
            @endphp
            <div class="col-md-6">
                <div class="small text-muted">{{ $label }}</div>
                @if ($points->isEmpty())
                    <p class="text-muted">{{ __('relays.no_samples') }}</p>
                @else
                    <svg viewBox="0 0 864 120" class="w-100 text-primary" role="img" aria-label="{{ $label }}">
                        @foreach ($points as $point)
                            @php
                                $x = intdiv($point['time'] - $windowStart, 300) * 3;
                                $high = max(1, round(118 * $point[$peak] / $maximum, 2));
                                $avg = max(1, round(118 * $point[$average] / $maximum, 2));
                            @endphp
                            <g fill="currentColor">
                                <title>{{ date('H:i', $point['time']) }} · {{ __('relays.average') }} {{ $format($point[$average]) }} · {{ __('relays.peak') }} {{ $format($point[$peak]) }}</title>
                                <rect x="{{ $x }}" y="{{ 120 - $high }}" width="2.8" height="{{ $high }}" opacity=".28" />
                                <rect x="{{ $x }}" y="{{ 120 - $avg }}" width="2.8" height="{{ $avg }}" />
                            </g>
                        @endforeach
                    </svg>
                    <div class="d-flex justify-content-between text-muted small">
                        <span>{{ date('H:i', $windowStart) }}</span>
                        <span>{{ __('relays.peak') }} {{ $format($points->max($peak)) }}</span>
                        <span>{{ date('H:i', $windowEnd) }}</span>
                    </div>
                @endif
            </div>
        @endforeach
    </div>
    <div class="small text-muted">{{ __('relays.trend_help') }}</div>
    @if ($canAudit)
        <div class="row g-3 mt-1">
            <div class="col-lg-7">
                <h6>{{ __('relays.recent_events') }}</h6>
                @forelse ($events as $event)
                    <div class="small border-top py-1 text-break">
                        {{ $event->created_at?->toDateTimeString() }} · {{ \App\Support\Label::get('audit_action', $event->action, $event->action) }}
                        <div class="text-muted">{{ $event->summary }}</div>
                    </div>
                @empty
                    <span class="text-muted">—</span>
                @endforelse
            </div>
            <div class="col-lg-5">
                <h6>{{ __('relays.deliveries') }}</h6>
                @php
                    $deliveryLabels = [
                        'sent' => __('relays.delivery_sent'),
                        'failed' => __('relays.delivery_failed'),
                        'suppressed' => __('relays.delivery_suppressed'),
                        'superseded' => __('relays.delivery_superseded'),
                    ];
                @endphp
                @forelse ($deliveries as $delivery)
                    <div class="small border-top py-1 text-break">
                        {{ $delivery->created_at?->toDateTimeString() }} · {{ \App\Services\AppriseNotifications::eventLabel($delivery->event) }}
                        · {{ $deliveryLabels[$delivery->status] ?? $delivery->status }}
                    </div>
                @empty
                    <span class="text-muted">—</span>
                @endforelse
            </div>
        </div>
    @endif
</section>
