@php
    $links = [
        [match ($state['heartbeat']) {
            'fresh' => 'success', 'timeout' => 'danger', 'delayed' => 'warning', default => 'secondary',
        }, $heartbeatLabels[$state['heartbeat']]],
        match ($state['tcp']) {
            '1' => ['success', __('relays.reachable')],
            '0' => ['danger', __('relays.unreachable')],
            default => ['secondary', __('relays.unprobed')],
        },
        [match ($state['wss']) {
            'ok' => 'success', 'down' => 'danger', default => 'secondary',
        }, 'WSS '.$wssLabels[$state['wss']]],
    ];
@endphp
<div class="d-flex flex-wrap flex-md-column align-items-start gap-1" role="group" aria-label="{{ __('relays.heartbeat') }} / TCP / WSS">
    @foreach ($links as [$color, $label])
        <span class="badge bg-{{ $color }}-subtle text-{{ $color }}"><i class="rd-dot"></i>{{ $label }}</span>
    @endforeach
</div>
