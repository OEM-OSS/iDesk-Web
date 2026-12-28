<div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="relay-form-title"
     wire:key="relay-form-{{ $editingId ?? $kind }}" x-data="{}" x-trap.noscroll="true"
     x-on:keydown.escape.window.prevent="$refs.dismiss.click()">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" wire:submit="save">
            <div class="modal-header">
                <h5 class="modal-title" id="relay-form-title">
                    {{ $editingId ? __('common.edit') : __('relays.add') }} · {{ $kinds[$kind] }}
                    @if ($editingId) <span class="text-muted">#{{ $editingId }}</span> @endif
                </h5>
                <button type="button" class="btn-close" x-ref="dismiss" wire:click="closePanel"
                        wire:loading.attr="disabled" aria-label="{{ __('common.close') }}"></button>
            </div>
            <div class="modal-body">
                @error('pool')
                    <div class="alert alert-danger" role="alert">{{ $message }}</div>
                @enderror

                <fieldset class="rd-inset mb-3">
                    <legend class="fs-15 fw-semibold mb-3">
                        <i class="ri-server-line text-primary me-1" aria-hidden="true"></i>{{ __('relays.identity_addresses') }}
                    </legend>
                    <div class="row g-3">
                        @foreach (['name' => 100, 'region' => 64, 'relay_group' => 64] as $field => $max)
                            <div class="col-sm-6 col-lg-3">
                                <label for="node-{{ $field }}" class="form-label">{{ $fields[$field] }}</label>
                                <input id="node-{{ $field }}" class="form-control @error('form.'.$field) is-invalid @enderror"
                                       wire:model="form.{{ $field }}" maxlength="{{ $max }}" @required($field !== 'region')>
                                @error('form.'.$field) <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                        @endforeach
                        <div class="col-sm-6 col-lg-3">
                            <label for="node-sort" class="form-label">{{ $fields['sort_order'] }}</label>
                            <input id="node-sort" class="form-control @error('form.sort_order') is-invalid @enderror"
                                   wire:model="form.sort_order" type="number" min="0" max="2147483647" required>
                            @error('form.sort_order') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                        @foreach (['advertise' => __('relays.advertise_example'), 'listen' => __('relays.listen_example'), 'probe' => __('relays.probe_example')] as $address => $example)
                            @continue($address === 'listen' && $kind !== 'managed')
                            @continue($address === 'probe' && $kind === 'embedded')
                            @php
                                // The node service reports duplicate endpoints without the form prefix.
                                $host = $address.'_host';
                                $port = $address.'_port';
                                $hostError = $errors->first('form.'.$host) ?: $errors->first($host);
                                $portError = $errors->first('form.'.$port) ?: $errors->first($port);
                            @endphp
                            <div class="col-sm-8">
                                <label for="node-{{ $host }}" class="form-label">{{ $fields[$host] }}</label>
                                <input id="node-{{ $host }}" @class(['form-control rd-mono', 'is-invalid' => $hostError])
                                       wire:model="form.{{ $host }}" maxlength="255" placeholder="{{ $example }}"
                                       @required($address === 'advertise')>
                                @if ($hostError) <div class="invalid-feedback">{{ $hostError }}</div> @endif
                            </div>
                            <div class="col-sm-4">
                                <label for="node-{{ $port }}" class="form-label">{{ $fields[$port] }}</label>
                                <input id="node-{{ $port }}" @class(['form-control', 'is-invalid' => $portError])
                                       wire:model="form.{{ $port }}" type="number" min="1" max="{{ $address === 'listen' ? 65533 : 65535 }}"
                                       @required($address !== 'probe')>
                                @if ($portError) <div class="invalid-feedback">{{ $portError }}</div> @endif
                            </div>
                        @endforeach
                    </div>
                    <div class="form-text mt-2">
                        @if ($kind === 'managed')
                            {{ __('relays.redeploy') }}
                        @elseif ($kind === 'embedded')
                            {{ __('relays.embedded_help') }}
                        @else
                            {{ __('relays.legacy_help') }}
                        @endif
                    </div>
                </fieldset>

                <fieldset class="rd-inset mb-3">
                    <legend class="fs-15 fw-semibold mb-3">
                        <i class="ri-global-line text-primary me-1" aria-hidden="true"></i>{{ __('relays.protocols') }}
                    </legend>
                    <label for="node-ws" class="form-label">{{ $fields['ws_url'] }}</label>
                    <input id="node-ws" class="form-control rd-mono @error('form.ws_url') is-invalid @enderror"
                           wire:model="form.ws_url" placeholder="wss://relay.example.com/ws/relay" maxlength="2048"
                           spellcheck="false" aria-describedby="node-ws-help">
                    @error('form.ws_url') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    <div class="form-text" id="node-ws-help">{{ __('relays.ws_help') }}</div>
                    <div class="row g-2 mt-2">
                        @foreach (['native_enabled', 'native_ws_enabled', 'wss_probe_enabled'] as $field)
                            <div class="col-md-4">
                                <div class="form-check form-switch">
                                    <input id="node-{{ $field }}" type="checkbox" role="switch" wire:model="form.{{ $field }}"
                                           class="form-check-input @error('form.'.$field) is-invalid @enderror">
                                    <label class="form-check-label" for="node-{{ $field }}">{{ $fields[$field] }}</label>
                                    @error('form.'.$field) <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                            </div>
                        @endforeach
                    </div>
                </fieldset>

                @if ($kind !== 'legacy')
                    <fieldset class="rd-inset mb-3">
                        <legend class="fs-15 fw-semibold mb-3">
                            <i class="ri-pulse-line text-primary me-1" aria-hidden="true"></i>{{ __('relays.capacity_thresholds') }}
                        </legend>
                        <div class="row g-3">
                            @foreach (['capacity_mbps', 'capacity_pairs', 'warn_pct', 'recover_pct'] as $field)
                                <div class="col-6 col-md-3">
                                    <label for="node-{{ $field }}" class="form-label">{{ $fields[$field] }}</label>
                                    <input id="node-{{ $field }}" class="form-control @error('form.'.$field) is-invalid @enderror"
                                           wire:model="form.{{ $field }}" type="number" min="{{ $field === 'warn_pct' ? 2 : 1 }}"
                                           max="{{ ['warn_pct' => 100, 'recover_pct' => 99][$field] ?? 2147483647 }}"
                                           @required(str_ends_with($field, '_pct'))>
                                    @error('form.'.$field) <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                            @endforeach
                        </div>
                        <div class="form-text mt-2">{{ __('relays.capacity_help') }}</div>
                    </fieldset>

                    <fieldset class="rd-inset mb-3">
                        <legend class="fs-15 fw-semibold mb-3">
                            <i class="ri-speed-line text-primary me-1" aria-hidden="true"></i>{{ __('relays.hard_limits') }}
                        </legend>
                        <div class="row g-3">
                            @foreach (['single', 'total'] as $field)
                                <div class="col-sm-6">
                                    <label for="node-{{ $field }}" class="form-label">{{ $fields['limits.'.$field] }} (Mb/s)</label>
                                    <input id="node-{{ $field }}" class="form-control @error('form.limits.'.$field) is-invalid @enderror"
                                           wire:model="form.limits.{{ $field }}" type="number" min="1" max="100000" required>
                                    @error('form.limits.'.$field) <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                            @endforeach
                            <div class="col-12">
                                <div class="form-check form-switch">
                                    <input id="node-slow-down" type="checkbox" role="switch" wire:model.live="form.limits.slowDown"
                                           class="form-check-input @error('form.limits.slowDown') is-invalid @enderror">
                                    <label class="form-check-label" for="node-slow-down">{{ $fields['limits.slowDown'] }}</label>
                                    @error('form.limits.slowDown') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                            </div>
                            @if (($form['limits']['slowDown'] ?? false) || $errors->hasAny(['form.limits.slowAfter', 'form.limits.slowAbove', 'form.limits.slowTo']))
                                @foreach (['slowAfter' => [__('settings.relay_minutes'), 10080], 'slowAbove' => ['%', 100], 'slowTo' => ['Mb/s', 100000]] as $field => [$unit, $max])
                                    <div class="col-md-4">
                                        <label for="node-{{ $field }}" class="form-label">{{ $fields['limits.'.$field] }} ({{ $unit }})</label>
                                        <input id="node-{{ $field }}" class="form-control @error('form.limits.'.$field) is-invalid @enderror"
                                               wire:model="form.limits.{{ $field }}" type="number" min="1" max="{{ $max }}" required>
                                        @error('form.limits.'.$field) <div class="invalid-feedback">{{ $message }}</div> @enderror
                                    </div>
                                @endforeach
                                <div class="col-12 form-text">{{ __('settings.relay_slow_down_help') }}</div>
                            @endif
                        </div>
                    </fieldset>
                @endif

                <div class="rd-inset">
                    <label for="node-note" class="form-label fs-15 fw-semibold">
                        <i class="ri-sticky-note-line text-primary me-1" aria-hidden="true"></i>{{ $fields['note'] }}
                    </label>
                    <textarea id="node-note" class="form-control @error('form.note') is-invalid @enderror"
                              rows="2" maxlength="4096" wire:model="form.note"></textarea>
                    @error('form.note') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" wire:click="closePanel" wire:loading.attr="disabled">{{ __('common.cancel') }}</button>
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="save">{{ __('common.save') }}</span>
                    <span wire:loading wire:target="save">
                        <span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>{{ __('common.saving') }}
                    </span>
                </button>
            </div>
        </form>
    </div>
</div>
<div class="modal-backdrop fade show"></div>
