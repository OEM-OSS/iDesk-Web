@php
    $tone = match ($state['load_band']) {
        'normal' => 'green', 'high' => 'amber', 'saturated' => 'red', default => 'muted',
    };
    $percent = isset($state['load_pct']) ? round($state['load_pct']) : null;
    $showWeight = $managed && $state['tcp'] === '1' && $node->native_enabled && ! $node->draining;
@endphp
<div class="rd-relay-load rd-tone-{{ $tone }}">
    <div class="d-flex align-items-center justify-content-between flex-wrap column-gap-2 small">
        <span class="rd-relay-status">{{ $bandLabels[$state['load_band']] }}</span>
        <strong>{{ $percent === null ? '—' : $percent.'%' }}</strong>
    </div>
    <div class="rd-barlist-track my-1" aria-hidden="true">
        <div class="rd-barlist-fill" style="width: {{ min(100, max(0, $percent ?? 0)) }}%"></div>
    </div>
    <small class="text-muted">{{ __('relays.weight') }} {{ $showWeight ? $state['weight'] : '—' }}</small>
</div>
