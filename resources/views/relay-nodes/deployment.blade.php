<div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="relay-deploy-title"
     wire:key="relay-deploy-{{ $deployment->id }}-{{ $deployment->credential?->generation }}"
     x-data="{ tab: 'bash' }" x-trap.noscroll="true" x-on:keydown.escape.window.prevent="$refs.dismiss.click()">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="relay-deploy-title">
                    <i class="ri-terminal-box-line text-primary me-1" aria-hidden="true"></i>{{ __('relays.deploy') }}
                </h5>
                <button type="button" class="btn-close" x-ref="dismiss" wire:click="closePanel"
                        wire:loading.attr="disabled" aria-label="{{ __('common.close') }}"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <div class="min-width-0">
                        <div class="fw-semibold text-break">{{ $deployment->name }}</div>
                        <div class="small text-muted">UID · <span class="rd-mono rd-select-all">{{ $deployment->node_uid }}</span></div>
                    </div>
                    @if ($deployment->credential && ! $deployment->credential->revoked_at)
                        <div class="small text-muted">
                            {{ __('relays.token_prefix') }} · <span class="rd-mono">{{ $deployment->credential->token_prefix }}…</span>
                        </div>
                    @else
                        <span class="badge bg-warning-subtle text-warning">{{ __('relays.reauthorize') }}</span>
                    @endif
                </div>

                @if ($issuedToken)
                    <div class="alert alert-warning mb-3" role="alert"
                         wire:key="issued-{{ $deployment->id }}-{{ $deployment->credential?->generation }}">
                        <label for="relay-issued-token" class="fw-semibold d-block mb-2">
                            <i class="ri-key-2-line me-1" aria-hidden="true"></i>{{ __('relays.token_once') }}
                        </label>
                        <div class="d-flex flex-column flex-sm-row gap-2">
                            <input id="relay-issued-token" type="text" readonly autocomplete="off" spellcheck="false"
                                   class="form-control rd-mono fs-16" aria-label="Node Token" value="{{ $issuedToken }}">
                            <button type="button" class="btn btn-primary flex-shrink-0" onclick="rdCopyTarget(this)"
                                    data-copy-target="relay-issued-token" data-copy-success="{{ __('relays.copied') }}"
                                    data-copy-failure="{{ __('relays.copy_failed') }}">
                                <i class="ri-file-copy-line me-1" aria-hidden="true"></i><span aria-live="polite">{{ __('relays.copy_token') }}</span>
                            </button>
                        </div>
                    </div>
                @endif

                @if ($templates)
                    @php
                        $uid = strtolower($deployment->node_uid);
                        $path = ['path' => '/opt/idesk/relay-'.$uid];
                        $tabs = [
                            'bash' => ['label' => __('relays.tab_bash'), 'help' => __('relays.help_bash')],
                            'compose' => ['label' => __('relays.tab_compose'), 'help' => __('relays.help_compose', $path)],
                            'panel' => ['label' => __('relays.tab_panel'), 'help' => __('relays.help_panel', $path)],
                            'token' => ['label' => __('relays.tab_token'), 'help' => __('relays.help_token', $path)],
                        ];
                    @endphp
                    {{-- Keep navigation local so switching tabs never consumes the issuing response. --}}
                    <div class="nav nav-tabs nav-bordered rd-relay-deploy-tabs mb-3" role="tablist" aria-labelledby="relay-deploy-title"
                         x-on:keydown.right.prevent="($event.target.nextElementSibling || $el.firstElementChild).focus()"
                         x-on:keydown.left.prevent="($event.target.previousElementSibling || $el.lastElementChild).focus()"
                         x-on:keydown.home.prevent="$el.firstElementChild.focus()" x-on:keydown.end.prevent="$el.lastElementChild.focus()">
                        @foreach ($tabs as $key => $tab)
                            <button type="button" class="nav-link" role="tab" id="relay-tab-{{ $key }}" aria-controls="relay-panel-{{ $key }}"
                                    :class="{ active: tab === '{{ $key }}' }" :tabindex="tab === '{{ $key }}' ? 0 : -1"
                                    :aria-selected="tab === '{{ $key }}' ? 'true' : 'false'"
                                    x-on:focus="tab = '{{ $key }}'" x-on:click="tab = '{{ $key }}'">
                                {{ $tab['label'] }}
                            </button>
                        @endforeach
                    </div>
                    @foreach ($tabs as $key => $tab)
                        <div id="relay-panel-{{ $key }}" role="tabpanel" aria-labelledby="relay-tab-{{ $key }}"
                             class="rd-inset p-0 overflow-hidden" x-show="tab === '{{ $key }}'"
                             @if ($key !== 'bash') style="display:none" @endif>
                            <div class="p-3">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                    <label class="fw-semibold mb-0" for="relay-command-{{ $key }}">
                                        <i class="ri-code-s-slash-line text-muted me-1" aria-hidden="true"></i>{{ $tab['label'] }}
                                    </label>
                                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="rdCopyTarget(this)"
                                            data-copy-target="relay-command-{{ $key }}" data-copy-success="{{ __('relays.copied') }}"
                                            data-copy-failure="{{ __('relays.copy_failed') }}">
                                        <i class="ri-file-copy-line me-1" aria-hidden="true"></i><span aria-live="polite">{{ __('relays.copy_command') }}</span>
                                    </button>
                                </div>
                                <div class="small text-muted mt-2 text-break" id="relay-help-{{ $key }}">
                                    {{ $tab['help'] }}
                                    @if ($key === 'bash')
                                        <span class="rd-mono d-block mt-1">$HOME/.config/idesk/relay-{{ $uid }}</span>
                                    @endif
                                </div>
                            </div>
                            <textarea id="relay-command-{{ $key }}" aria-describedby="relay-help-{{ $key }}" rows="12"
                                      class="rd-relay-code rd-mono d-block w-100 border-0 p-3" wrap="off"
                                      spellcheck="false" readonly>{{ $templates[$key] }}</textarea>
                        </div>
                    @endforeach
                    <p class="form-text mb-0 mt-3">{{ __('relays.volume_help') }}</p>
                @else
                    <div class="alert alert-warning mb-0" role="alert">{{ __('relays.no_command') }}</div>
                @endif
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" wire:click="closePanel" wire:loading.attr="disabled">{{ __('common.close') }}</button>
            </div>
        </div>
    </div>
</div>
<div class="modal-backdrop fade show"></div>
