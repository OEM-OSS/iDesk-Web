@php
    [$tone, $icon, $type] = match ($node->kind) {
        'embedded' => ['purple', 'ri-home-5-line', __('relays.embedded')],
        'legacy' => ['muted', 'ri-history-line', __('relays.legacy')],
        default => ['blue', 'ri-server-line', __('relays.managed')],
    };
@endphp
<div class="rd-cell rd-relay-identity">
    <span class="rd-avatar rd-tone-{{ $tone }}" title="{{ $type }}"><i class="{{ $icon }}"></i></span>
    <div class="min-width-0">
        <div class="d-flex flex-wrap align-items-center gap-1">
            <span class="rd-cell-title">{{ $node->name }}</span><small class="text-muted">#{{ $node->id }}</small>
            @if ($node->kind !== 'managed')
                <span class="badge bg-secondary-subtle text-secondary">{{ $type }}</span>
            @else
                <span class="visually-hidden">{{ $type }}</span>
            @endif
            @if ($state['web_default'])
                <span class="badge bg-primary-subtle text-primary">{{ __('relays.web_default') }}</span>
            @endif
            @unless ($node->enabled)
                <span class="badge bg-secondary-subtle text-secondary">{{ __('common.disabled') }}</span>
            @endunless
            @if ($node->draining)
                <span class="badge bg-warning-subtle text-warning" title="{{ $drainLabels[$state['drain']] }}">{{ __('relays.draining') }}</span>
            @endif
        </div>
        <div class="rd-cell-sub">
            <span class="rd-mono">{{ $node->endpoint() }}</span>
            @if ($node->region) · {{ $node->region }} @endif · {{ $node->relay_group }}
        </div>
        @if ($state['embedded_off'])
            <span class="badge bg-secondary-subtle text-secondary">{{ __('relays.embedded_off') }}</span>
        @elseif ($node->kind !== 'legacy')
            @if (! $state['authorized'])
                <span class="badge bg-warning-subtle text-warning">{{ __('relays.reauthorize') }}</span>
            @elseif (! $node->registered_at)
                <span class="badge bg-secondary-subtle text-secondary">{{ __('relays.pending') }}</span>
            @elseif (! $state['synced'])
                <span class="badge bg-warning-subtle text-warning">{{ __('relays.not_synced') }}</span>
            @else
                <small class="text-muted"><i class="ri-check-double-line text-success"></i> {{ __('relays.synced') }}</small>
            @endif
        @endif
    </div>
</div>
