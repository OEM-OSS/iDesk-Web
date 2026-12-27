<div>
    @if ($errors->any())
        <div class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif
    @if (! $migrated)
        <div class="card"><div class="card-body">
            <h5>{{ __('relays.import') }}</h5>
            <p>{{ __('relays.import_help') }}</p>
            @if ($canManage)
                <button class="btn btn-primary" wire:click="migrate" wire:confirm="{{ __('relays.confirm_import') }}" wire:loading.attr="disabled">{{ __('relays.import') }}</button>
            @endif
        </div></div>
    @else
        @if ($canManage && $deployment)
            <div class="card" wire:key="deployment-{{ $deployment->id }}" x-init="$el.scrollIntoView({block: 'nearest'})">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <h5 class="card-title mb-0">{{ __('relays.deploy') }} · {{ $deployment->name }}</h5>
                    <button class="btn btn-sm btn-light" wire:click="closePanel">{{ __('common.close') }}</button>
                </div>
                <div class="card-body">
                    @if ($issuedToken)
                        <p class="text-warning">{{ __('relays.token_once') }}</p>
                        <div class="input-group mb-3" wire:key="issued-{{ $deployment->id }}-{{ $deployment->credential?->generation }}">
                            <input type="text" readonly autocomplete="off" class="form-control rd-mono" aria-label="Node Token" value="{{ $issuedToken }}">
                            <button class="btn btn-outline-primary" type="button" onclick="rdCopyPrevious(this)"><i class="ri-file-copy-line me-1"></i>{{ __('relays.copy_token') }}</button>
                        </div>
                    @endif
                    @if ($templates)
                        @php
                            $path = ['path' => '/opt/idesk/relay-'.strtolower($deployment->node_uid)];
                            $tabs = [
                                'bash' => ['label' => __('relays.tab_bash'), 'help' => __('relays.help_bash')],
                                'compose' => ['label' => __('relays.tab_compose'), 'help' => __('relays.help_compose', $path)],
                                'panel' => ['label' => __('relays.tab_panel'), 'help' => __('relays.help_panel', $path)],
                                'token' => ['label' => __('relays.tab_token'), 'help' => __('relays.help_token', $path)],
                            ];
                        @endphp
                        {{-- Switch locally. A server round trip would discard the one-time token. --}}
                        <div x-data="{ tab: 'bash' }">
                            <div class="nav nav-pills gap-1 mb-3">
                                @foreach ($templates as $key => $text)
                                    <button type="button" class="nav-link border" :class="{active: tab === '{{ $key }}'}"
                                            :aria-pressed="tab === '{{ $key }}'" x-on:click="tab = '{{ $key }}'">
                                        {{ $tabs[$key]['label'] }}
                                    </button>
                                @endforeach
                            </div>
                            @foreach ($templates as $key => $text)
                                <div x-show="tab === '{{ $key }}'" @if ($key !== 'bash') style="display:none" @endif>
                                    <p class="text-break">{{ $tabs[$key]['help'] }}</p>
                                    <textarea class="form-control rd-mono mb-2" readonly rows="13" spellcheck="false" aria-label="{{ $tabs[$key]['label'] }}">{{ $text }}</textarea>
                                    <button class="btn btn-outline-primary" type="button" onclick="rdCopyPrevious(this)"><i class="ri-file-copy-line me-1"></i>{{ __('relays.copy_command') }}</button>
                                </div>
                            @endforeach
                            <p class="form-text mb-0">{{ __('relays.volume_help') }}</p>
                        </div>
                    @else
                        <div class="alert alert-warning">{{ __('relays.no_command') }}</div>
                    @endif
                </div>
            </div>
        @elseif ($canManage && $kind)
            @include('relay-nodes.form')
        @endif

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h5 class="mb-1">{{ __('relays.counts', ['enabled' => $summary['enabled'], 'configured' => $summary['configured']]) }}</h5>
                        <div class="text-muted">{{ __('relays.automatic') }}</div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-light" wire:click="$refresh" wire:loading.attr="disabled"><i class="ri-refresh-line me-1"></i>{{ __('relays.refresh') }}</button>
                        @if ($canManage)
                            <button class="btn btn-outline-primary" wire:click="newNode(true)">{{ __('relays.add_legacy') }}</button>
                            <button class="btn btn-primary" wire:click="newNode"><i class="ri-add-line me-1"></i>{{ __('relays.add') }}</button>
                        @endif
                    </div>
                </div>
                @if ($review)
                    <div class="alert alert-warning mt-3 mb-0">{{ __('relays.review') }}</div>
                @endif
                @if ($summary['legacy_hbbs'])
                    <div class="alert alert-warning mt-3 mb-0">{{ __('relays.legacy_hbbs') }}</div>
                @endif
                @if ($managed)
                    <div class="mt-3 d-flex flex-wrap align-items-center gap-2">
                        <strong>{{ __('relays.scheduling') }}</strong>
                        <span>{{ __($scheduling ? 'common.enabled' : 'common.disabled') }}</span>
                        @if ($canManage)
                            <button class="btn btn-sm btn-outline-primary" wire:click="scheduling({{ $scheduling ? 'false' : 'true' }})"
                                    wire:loading.attr="disabled" wire:confirm="{{ __('relays.schedule_confirm') }}">
                                {{ $scheduling ? __('relays.disable') : __('relays.enable') }}
                            </button>
                        @endif
                        <small class="text-muted">{{ __('relays.schedule_help') }}</small>
                    </div>
                @else
                    <div class="alert alert-warning mt-3 mb-0">
                        <strong>{{ __('relays.unmanaged') }}</strong>
                        <p class="my-2">{{ __('relays.take_over_help', ['count' => $publishCount]) }}</p>
                        @if ($canManage)
                            <label class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" wire:model="confirmed">
                                <span class="form-check-label">{{ __('relays.review_first') }}</span>
                            </label>
                            <button class="btn btn-warning" wire:click="takeOver({{ $summary['version'] }})"
                                    wire:loading.attr="disabled" wire:confirm="{{ $publishCount ? __('relays.confirm_take_over') : __('relays.confirm_empty') }}">{{ __('relays.take_over') }}</button>
                        @endif
                    </div>
                @endif
            </div>
        </div>

        @php
            $ids = $nodes->getCollection()->pluck('id')->all();
            // Re-render the child immediately after pool edits or a manual refresh with a new ACK.
            $monitorKey = 'relay-monitor-'.sha1(json_encode([
                $ids, $managed, $scheduling, $summary['legacy_hbbs'],
                $summary['version'], $summary['applied_version'], $summary['probes'],
            ]));
        @endphp
        @livewire(App\Livewire\RelayNodeMonitor::class, ['ids' => $ids], key($monitorKey))

        @forelse ($nodes as $node)
            @php
                $legacy = $node->kind === 'legacy';
                $embedded = $node->kind === 'embedded';
                $isWeb = $node->node_uid === $summary['web_node_uid'];
                $authorized = $node->credential && ! $node->credential->revoked_at;
                $keyMatches = $fingerprint && $node->key_fingerprint === $fingerprint;
            @endphp
            <div class="card" id="relay-config-{{ $node->id }}" wire:key="relay-{{ $node->id }}">
                <div class="card-body">
                    <div class="row g-3 align-items-start">
                        <div class="col-md-4 text-break">
                            <h5 class="mb-1">{{ $node->name }} <small class="text-muted">#{{ $node->id }}</small></h5>
                            <div class="rd-mono">{{ $node->endpoint() }}</div>
                            <span class="text-muted">{{ $kinds[$node->kind] }} · {{ $node->relay_group }} @if ($node->region) · {{ $node->region }} @endif</span>
                            @if ($isWeb)<span class="badge bg-primary-subtle text-primary">{{ __('relays.web_default') }}</span>@endif
                        </div>
                        <div class="col-6 col-md-3">
                            <span class="badge {{ $node->enabled ? 'bg-primary-subtle text-primary' : 'bg-secondary-subtle text-secondary' }}">{{ __($node->enabled ? 'common.enabled' : 'common.disabled') }}</span>
                            @if ($embedded && ! config('idesk.embedded_hbbr'))
                                <div class="text-muted">{{ __('relays.embedded_off') }}</div>
                            @elseif (! $legacy && ! $authorized)
                                <div class="text-warning">{{ __('relays.reauthorize') }}</div>
                            @endif
                            @if ($node->draining)<span class="badge bg-warning-subtle text-warning">{{ __('relays.draining') }}</span>@endif
                        </div>
                        <div class="col-6 col-md-5">
                            @if ($legacy)
                                <span class="text-muted">{{ __('relays.legacy_help') }}</span>
                            @else
                                <div>{{ __('relays.capacity') }} · {{ $node->capacity_mbps ?? '—' }} Mbps · {{ $node->capacity_pairs ?? '—' }} {{ __('relays.pairs') }}</div>
                                <div class="text-muted">{{ __('relays.thresholds', ['warn' => $node->warn_pct, 'recover' => $node->recover_pct]) }}</div>
                                @if ($node->capacity_mbps * 1000000 > \App\Services\RelayLimits::normalize($node->limits ?? [])['total'] * 1048576)
                                    <div class="text-warning">{{ __('relays.capacity_capped') }}</div>
                                @endif
                            @endif
                        </div>
                    </div>
                    <details class="mt-3">
                        <summary class="text-primary">{{ __('common.view_details') }}</summary>
                        <div class="row g-2 mt-1 text-break">
                            <div class="col-md-6">
                                <div>UID <code>{{ $node->node_uid }}</code></div>
                                <div>{{ __('relays.native_enabled') }} · {{ __($node->native_enabled ? 'common.enabled' : 'common.disabled') }}</div>
                                <div>{{ __('relays.native_ws_enabled') }} · {{ __($node->native_ws_enabled ? 'common.enabled' : 'common.disabled') }}</div>
                                <div>{{ __('relays.ws_url') }} · {{ $node->ws_url ?: '—' }}</div>
                                <div>{{ __('relays.probe') }} · {{ \App\Services\RelayAddress::format($node->probe_host ?: $node->advertise_host, $node->probe_port ?: $node->advertise_port) }}</div>
                                @if ($node->note)<div>{{ __('common.note') }} · {{ $node->note }}</div>@endif
                            </div>
                            @unless ($legacy)
                                <div class="col-md-6">
                                    <div>{{ __('relays.listen') }} · {{ \App\Services\RelayAddress::format($node->listen_host ?: '0.0.0.0', $node->listen_port) }}</div>
                                    <div>{{ __('settings.relay_bandwidth') }} · {{ __('relays.rates', \App\Services\RelayLimits::normalize($node->limits ?? [])) }}</div>
                                    <div>{{ __('relays.key') }} · {{ $node->key_fingerprint ? ($keyMatches ? __('relays.matches') : __('relays.mismatch')) : '—' }}</div>
                                    @if ($node->key_fingerprint)<code>{{ $node->key_fingerprint }}</code>@endif
                                    @if ($authorized)<div>Token · <code>{{ $node->credential->token_prefix }}…</code></div>@endif
                                </div>
                            @endunless
                        </div>
                    </details>
                    @if ($canManage || $canAudit)
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            @if ($canAudit)
                                <a class="btn btn-sm btn-light" href="{{ route('logs.connections', ['relayNode' => $node->id]) }}">{{ __('common.connections') }}</a>
                            @endif
                            @if ($canManage)
                                <button class="btn btn-sm btn-outline-primary" wire:click="edit({{ $node->id }})">{{ __('common.edit') }}</button>
                                @if ($managed)
                                    <button class="btn btn-sm btn-outline-warning" wire:click="drain({{ $node->id }}, {{ $node->draining ? 'false' : 'true' }})"
                                            wire:confirm="{{ $node->draining ? __('relays.resume_help') : __('relays.drain_help') }}" wire:loading.attr="disabled">{{ $node->draining ? __('relays.resume') : __('relays.drain') }}</button>
                                @endif
                                <button class="btn btn-sm btn-light" wire:click="enable({{ $node->id }}, {{ $node->enabled ? 'false' : 'true' }})"
                                        @if ($node->enabled) wire:confirm="{{ __('relays.confirm_disable') }}" @endif>{{ $node->enabled ? __('relays.disable') : __('relays.enable') }}</button>
                                @if ($isWeb)
                                    <button class="btn btn-sm btn-light" wire:click="setWeb(null)" wire:confirm="{{ __('relays.confirm_clear') }}">{{ __('relays.clear_web') }}</button>
                                @elseif ($node->enabled && ! $node->draining && $node->ws_url)
                                    <button class="btn btn-sm btn-light" wire:click="setWeb({{ $node->id }})" wire:confirm="{{ __('relays.confirm_web') }}">{{ __('relays.set_web') }}</button>
                                @endif
                                @unless ($embedded)
                                    @if (! $legacy && $authorized)
                                        <button class="btn btn-sm btn-light" wire:click="deployment({{ $node->id }})">{{ __('relays.deploy') }}</button>
                                        <button class="btn btn-sm btn-light" wire:click="revoke({{ $node->id }})" wire:confirm="{{ __('relays.confirm_revoke') }}">{{ __('relays.revoke') }}</button>
                                    @endif
                                    <button class="btn btn-sm btn-light" wire:click="issue({{ $node->id }})" wire:loading.attr="disabled"
                                            wire:confirm="{{ $legacy ? __('relays.confirm_upgrade') : __('relays.confirm_rotate') }}">{{ $legacy ? __('relays.upgrade') : __('relays.rotate') }}</button>
                                    <button class="btn btn-sm btn-outline-danger" wire:click="delete({{ $node->id }})" wire:confirm="{{ __('relays.confirm_delete') }}">{{ __('common.delete') }}</button>
                                @endunless
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        @empty
            <div class="card"><div class="card-body text-muted">{{ __('relays.no_nodes') }}</div></div>
        @endforelse
        {{ $nodes->links() }}
    @endif
</div>
