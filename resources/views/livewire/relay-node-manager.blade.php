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
                    @if ($command)
                        <p>{{ __('relays.deploy_help') }}</p>
                        <textarea class="form-control rd-mono mb-2" readonly rows="10" aria-label="{{ __('relays.deploy') }}">{{ $command }}</textarea>
                        <button class="btn btn-outline-primary" type="button" onclick="rdCopyPrevious(this)"><i class="ri-file-copy-line me-1"></i>{{ __('relays.copy_command') }}</button>
                    @else
                        <div class="alert alert-warning">{{ __('relays.no_command') }}</div>
                    @endif
                </div>
            </div>
        @elseif ($canManage && $kind)
            @include('relay-nodes.form')
        @endif

        <div class="card" @if ($managed && ! $kind && ! $deployment && ! $errors->any()) wire:poll.15s.visible @endif>
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div>
                        <h5 class="mb-1">{{ __('relays.counts', ['enabled' => $summary['enabled'], 'configured' => $summary['configured']]) }}</h5>
                        @if ($managed)
                            <div class="text-muted">{{ $status }} · {{ __('relays.active_count', ['count' => $summary['active'], 'published' => $summary['published']]) }}</div>
                        @endif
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
                    <div class="mt-3">
                        {{ __('relays.pool_version') }} <code>{{ $summary['version'] }}</code> ·
                        @if ($summary['legacy_hbbs'])
                            <span class="text-warning">{{ __('relays.unmanaged') }}</span>
                        @elseif ($summary['applied_version'] === $summary['version'])
                            <span class="text-success">{{ __('relays.confirmed') }}</span>
                        @else
                            <span class="text-warning">{{ __('relays.waiting') }}</span>
                        @endif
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
                <p class="form-text mb-0">{{ __('relays.automatic') }} {{ __('relays.probe_help') }}</p>
            </div>
        </div>

        @forelse ($nodes as $node)
            @php
                $probe = $summary['probes'][$node->node_uid] ?? '?';
                $legacy = $node->kind === 'legacy';
                $embedded = $node->kind === 'embedded';
                $isWeb = $node->node_uid === $summary['web_node_uid'];
                $authorized = $node->credential && ! $node->credential->revoked_at;
                $keyMatches = $fingerprint && $node->key_fingerprint === $fingerprint;
                $synced = $node->applied_version === $node->config_version && $keyMatches && ! $node->last_error;
            @endphp
            <div class="card" wire:key="relay-{{ $node->id }}">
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
                            @elseif (! $legacy && ! $node->registered_at)
                                <div class="text-muted">{{ __('relays.pending') }}</div>
                            @endif
                            <div class="{{ $probe === '1' ? 'text-success' : ($probe === '0' ? 'text-danger' : 'text-muted') }}">
                                {{ $probe === '1' ? __('relays.reachable') : ($probe === '0' ? __('relays.unreachable') : __('relays.unprobed')) }}
                            </div>
                        </div>
                        <div class="col-6 col-md-5">
                            @if ($legacy)
                                <span class="text-muted">{{ __('relays.legacy_help') }}</span>
                            @else
                                <div>{{ $synced ? __('relays.synced') : __('relays.not_synced') }} · {{ $node->server_version ?: '—' }}</div>
                                <span class="text-muted">{{ __('relays.versions', ['desired' => $node->config_version, 'applied' => $node->applied_version ?? '—']) }}</span>
                                <div class="text-muted">{{ __('relays.last_sync') }} {{ $node->last_sync_at?->toDateTimeString() ?? '—' }}</div>
                                @if ($node->last_error)<div class="text-danger text-break">{{ $node->last_error }}</div>@endif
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
                                <button class="btn btn-sm btn-light" wire:click="enable({{ $node->id }}, {{ $node->enabled ? 'false' : 'true' }})"
                                        @if ($node->enabled) wire:confirm="{{ __('relays.confirm_disable') }}" @endif>{{ $node->enabled ? __('relays.disable') : __('relays.enable') }}</button>
                                @if ($isWeb)
                                    <button class="btn btn-sm btn-light" wire:click="setWeb(null)" wire:confirm="{{ __('relays.confirm_clear') }}">{{ __('relays.clear_web') }}</button>
                                @elseif ($node->enabled && $node->ws_url)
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
