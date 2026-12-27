<form wire:submit="save" wire:key="relay-form-{{ $editingId ?? $kind }}" class="card" x-init="$el.scrollIntoView({block: 'nearest'})">
    <div class="card-header">
        <h5 class="card-title mb-0">{{ $editingId ? __('common.edit') : __('relays.add') }} · {{ $kinds[$kind] }}</h5>
    </div>
    <div class="card-body">
        <div class="row g-3">
            @foreach (['name', 'region', 'relay_group', 'sort_order'] as $field)
                <div class="col-sm-6 col-lg-3">
                    <label for="node-{{ $field }}" class="form-label">{{ $fields[$field] }}</label>
                    <input class="form-control" id="node-{{ $field }}" wire:model="form.{{ $field }}"
                           type="{{ $field === 'sort_order' ? 'number' : 'text' }}" @required($field !== 'region')>
                </div>
            @endforeach
            @foreach (['advertise' => __('relays.advertise_example'), 'listen' => __('relays.listen_example'), 'probe' => __('relays.probe_example')] as $address => $example)
                @continue($address === 'listen' && $kind !== 'managed')
                @continue($address === 'probe' && $kind === 'embedded')
                <div class="col-sm-8">
                    <label for="node-{{ $address }}-host" class="form-label">{{ $fields[$address.'_host'] }}</label>
                    <input id="node-{{ $address }}-host" class="form-control rd-mono" wire:model="form.{{ $address }}_host"
                           placeholder="{{ $example }}" @required($address === 'advertise')>
                </div>
                <div class="col-sm-4">
                    <label for="node-{{ $address }}-port" class="form-label">{{ $fields[$address.'_port'] }}</label>
                    <input id="node-{{ $address }}-port" class="form-control" wire:model="form.{{ $address }}_port" type="number"
                           min="1" max="{{ $address === 'listen' ? 65533 : 65535 }}" @required($address !== 'probe')>
                </div>
            @endforeach
            @if ($kind === 'managed')
                <div class="form-text">{{ __('relays.redeploy') }}</div>
            @elseif ($kind === 'embedded')
                <div class="form-text">{{ __('relays.embedded_help') }}</div>
            @else
                <div class="form-text">{{ __('relays.legacy_help') }}</div>
            @endif
            <div class="col-12">
                <label for="node-ws" class="form-label">{{ __('relays.ws_url') }}</label>
                <input id="node-ws" class="form-control rd-mono" wire:model="form.ws_url" placeholder="wss://relay.example.com/ws/relay">
                <div class="form-text">{{ __('relays.ws_help') }}</div>
            </div>
            @foreach (['native_enabled', 'native_ws_enabled', 'wss_probe_enabled'] as $field)
                <div class="col-md-4">
                    <label class="form-check form-switch">
                        <input type="checkbox" class="form-check-input" role="switch" wire:model="form.{{ $field }}">
                        <span class="form-check-label">{{ $fields[$field] }}</span>
                    </label>
                </div>
            @endforeach
        </div>
        @if ($kind !== 'legacy')
            <fieldset class="mt-4">
                <legend class="fs-15 fw-semibold">{{ __('relays.capacity') }}</legend>
                <div class="row g-3">
                    @foreach (['capacity_mbps', 'capacity_pairs', 'warn_pct', 'recover_pct'] as $field)
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label" for="node-{{ $field }}">{{ $fields[$field] }}</label>
                            <input class="form-control" type="number" id="node-{{ $field }}" wire:model="form.{{ $field }}"
                                   min="{{ $field === 'warn_pct' ? 2 : 1 }}" max="{{ ['warn_pct' => 100, 'recover_pct' => 99][$field] ?? 2147483647 }}"
                                   @required(str_ends_with($field, '_pct'))>
                        </div>
                    @endforeach
                </div>
                <div class="form-text">{{ __('relays.capacity_help') }}</div>
            </fieldset>
            <fieldset class="mt-4">
                <legend class="fs-15 fw-semibold">{{ __('settings.relay_bandwidth') }}</legend>
                <div class="row g-3">
                    @foreach (['single', 'total'] as $field)
                        <div class="col-sm-6">
                            <label for="node-{{ $field }}" class="form-label">{{ $fields['limits.'.$field] }} (Mb/s)</label>
                            <input type="number" id="node-{{ $field }}" class="form-control" min="1" max="100000" required wire:model="form.limits.{{ $field }}">
                        </div>
                    @endforeach
                    <div class="col-12">
                        <label class="form-check form-switch">
                            <input type="checkbox" class="form-check-input" role="switch" wire:model.live="form.limits.slowDown">
                            <span class="form-check-label">{{ __('settings.relay_slow_down') }}</span>
                        </label>
                    </div>
                    @if ($form['limits']['slowDown'] ?? false)
                        @foreach (['slowAfter' => [__('settings.relay_minutes'), 10080], 'slowAbove' => ['%', 100], 'slowTo' => ['Mb/s', 100000]] as $field => [$unit, $max])
                            <div class="col-md-4">
                                <label for="node-{{ $field }}" class="form-label">{{ $fields['limits.'.$field] }} ({{ $unit }})</label>
                                <input type="number" id="node-{{ $field }}" class="form-control" min="1" max="{{ $max }}" required wire:model="form.limits.{{ $field }}">
                            </div>
                        @endforeach
                        <div class="form-text">{{ __('settings.relay_slow_down_help') }}</div>
                    @endif
                </div>
            </fieldset>
        @endif
        <div class="mt-3">
            <label for="node-note" class="form-label">{{ __('common.note') }}</label>
            <textarea id="node-note" class="form-control" rows="2" maxlength="4096" wire:model="form.note"></textarea>
        </div>
        <div class="d-flex gap-2 mt-3">
            <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">{{ __('common.save') }}</button>
            <button type="button" class="btn btn-light" wire:click="closePanel">{{ __('common.cancel') }}</button>
        </div>
    </div>
</form>
