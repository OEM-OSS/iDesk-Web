@php
    $tone = match ($summary['status']) {
        'healthy' => 'green',
        'unavailable' => 'red',
        default => 'amber',
    };
    $confirmed = $summary['applied_version'] === $summary['version'] && ! $summary['legacy_hbbs'];
    $stats = [
        'pool' => [$tone, 'ri-server-line', __('relays.online'), $summary['active'], '/ '.$summary['published']],
        'pairs' => ['blue', 'ri-links-line', __('relays.active_pairs').' / '.__('relays.waiting_pairs'),
            $summary['active_pairs'] ?? '—', '/ '.($summary['waiting_pairs'] ?? '—')],
        'rate' => ['teal', 'ri-pulse-line', __('relays.throughput_bps'),
            isset($summary['throughput_bps']) ? number_format($summary['throughput_bps'] / 1000000, 2) : '—', 'Mbps'],
        'traffic' => ['purple', 'ri-database-2-line', $periods[1], ...explode(' ', $bytes($traffic['all'][1]['bytes'] ?? 0))],
    ];
@endphp
<div class="rd-stat-grid rd-stat-grid-4 rd-relay-stats" aria-label="{{ __('relays.monitor') }}" role="group">
    @foreach ($stats as $key => [$color, $icon, $label, $value, $unit])
        <div class="card">
            <div class="card-body">
                <div class="rd-stat rd-tone-{{ $color }}">
                    <div class="rd-stat-head">
                        <span class="rd-stat-icon"><i class="{{ $icon }}" aria-hidden="true"></i></span>
                        <div class="min-width-0">
                            <div class="rd-stat-label">{{ $label }}</div>
                            <div class="rd-stat-value">{{ $value }} <small>{{ $unit }}</small></div>
                        </div>
                    </div>
                    <div class="rd-stat-foot">
                        @if ($key === 'pool')
                            <span class="rd-relay-status" title="{{ __('relays.counts', ['enabled' => $summary['enabled'], 'configured' => $summary['configured']]) }}">
                                <i class="rd-dot"></i>{{ $poolLabels[$summary['status']] }}
                            </span>
                            <span>{{ __('common.enabled') }} {{ $summary['enabled'] }} · {{ __('relays.active_count', ['count' => $summary['active'], 'published' => $summary['published']]) }}</span>
                            @if ($managed)
                                <div class="d-flex flex-wrap column-gap-2">
                                    <span class="rd-mono" title="{{ __('relays.pool_version') }}">v{{ $summary['version'] }}</span>
                                    @if ($summary['legacy_hbbs'])
                                        <span class="text-warning">{{ __('relays.unmanaged') }}</span>
                                    @else
                                        <span class="{{ $confirmed ? 'text-success' : 'text-warning' }}"
                                              title="{{ $confirmed ? __('relays.confirmed') : __('relays.waiting') }}">
                                            hbbs {{ $confirmed ? __('relays.ack') : __('relays.pending_ack') }}
                                        </span>
                                    @endif
                                </div>
                            @endif
                        @elseif ($key === 'pairs')
                            <span>{{ __('relays.draining') }} <strong>{{ $summary['draining'] }}</strong></span>
                            <span @class(['text-warning' => $summary['high_load']])>{{ __('relays.band_high') }} <strong>{{ $summary['high_load'] }}</strong></span>
                            <span @class(['text-danger' => $summary['heartbeat_timeout']])>{{ __('relays.heartbeat_timeout') }} <strong>{{ $summary['heartbeat_timeout'] }}</strong></span>
                        @elseif ($key === 'rate')
                            <span>{{ __('relays.samples', ['count' => $summary['sampled_nodes']]) }}</span>
                            @if ($managed)
                                <span>{{ __('relays.web_default') }}
                                    <strong class="{{ $summary['web_available'] ? 'text-success' : 'text-warning' }}">
                                        {{ $summary['web_available'] ? __('relays.web_ready') : __('relays.web_unavailable') }}
                                    </strong>
                                </span>
                            @endif
                        @else
                            @foreach ([7, 30] as $days)
                                <div class="d-flex justify-content-between gap-1 flex-wrap">
                                    <span>{{ $periods[$days] }}</span><strong>{{ $bytes($traffic['all'][$days]['bytes'] ?? 0) }}</strong>
                                </div>
                            @endforeach
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endforeach
</div>
