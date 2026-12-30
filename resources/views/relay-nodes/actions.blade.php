@php
    $open = $selectedId === $node->id;
    $inspect = $open ? __('common.close') : __('relays.inspect');
    $legacy = $node->kind === 'legacy';
@endphp
<div class="rd-mini-acts justify-content-end">
    <button type="button" class="rd-iconbtn {{ $open ? 'text-primary' : '' }}" wire:click="details({{ $node->id }})"
            title="{{ $inspect }}" aria-label="{{ $inspect }}" aria-expanded="{{ $open ? 'true' : 'false' }}">
        <i class="ri-line-chart-line"></i>
    </button>
    @if ($canManage)
        <button type="button" class="rd-iconbtn" wire:click="$parent.edit({{ $node->id }})"
                title="{{ __('common.edit') }}" aria-label="{{ __('common.edit') }}"><i class="ri-pencil-line"></i></button>
    @endif
    @if ($canManage || $canViewLogs)
        <div class="dropdown">
            <button type="button" class="rd-iconbtn" data-bs-toggle="dropdown" data-bs-config='{ "popperConfig": { "strategy": "fixed" } }'
                    title="{{ __('relays.more') }}" aria-label="{{ __('relays.more') }}" aria-expanded="false">
                <i class="ri-more-2-fill"></i>
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
                @if ($canViewLogs)
                    <li><a class="dropdown-item" href="{{ route('logs.connections', ['relayNode' => $node->id]) }}">
                        <i class="ri-history-line me-2"></i>{{ __('common.connections') }}
                    </a></li>
                @endif
                @if ($canManage)
                    @if ($managed)
                        <li><button type="button" class="dropdown-item" wire:click="$parent.drain({{ $node->id }}, {{ $node->draining ? 'false' : 'true' }})"
                                    wire:confirm="{{ $node->draining ? __('relays.resume_help') : __('relays.drain_help') }}" wire:loading.attr="disabled">
                            <i class="ri-tools-line me-2"></i>{{ $node->draining ? __('relays.resume') : __('relays.drain') }}
                        </button></li>
                    @endif
                    <li><button type="button" class="dropdown-item" wire:click="$parent.enable({{ $node->id }}, {{ $node->enabled ? 'false' : 'true' }})"
                                @if ($node->enabled) wire:confirm="{{ __('relays.confirm_disable') }}" @endif>
                        <i class="ri-shut-down-line me-2"></i>{{ $node->enabled ? __('relays.disable') : __('relays.enable') }}
                    </button></li>
                    @if ($state['web_default'])
                        <li><button type="button" class="dropdown-item" wire:click="$parent.setWeb(null)" wire:confirm="{{ __('relays.confirm_clear') }}">
                            <i class="ri-global-line me-2"></i>{{ __('relays.clear_web') }}
                        </button></li>
                    @elseif ($node->enabled && ! $node->draining && $node->ws_url)
                        <li><button type="button" class="dropdown-item" wire:click="$parent.setWeb({{ $node->id }})" wire:confirm="{{ __('relays.confirm_web') }}">
                            <i class="ri-global-line me-2"></i>{{ __('relays.set_web') }}
                        </button></li>
                    @endif
                    @if ($node->kind !== 'embedded')
                        <li><hr class="dropdown-divider"></li>
                        @if (! $legacy && $state['authorized'])
                            <li><button type="button" class="dropdown-item" wire:click="$parent.deployment({{ $node->id }})">
                                <i class="ri-terminal-box-line me-2"></i>{{ __('relays.deploy') }}
                            </button></li>
                        @endif
                        <li><button type="button" class="dropdown-item" wire:click="$parent.issue({{ $node->id }})" wire:loading.attr="disabled"
                                    wire:confirm="{{ $legacy ? __('relays.confirm_upgrade') : __('relays.confirm_rotate').' '.__('relays.key_conflict') }}">
                            <i class="ri-key-2-line me-2"></i>{{ $legacy ? __('relays.upgrade') : __('relays.rotate') }}
                        </button></li>
                        <li><hr class="dropdown-divider"></li>
                        @if (! $legacy && $state['authorized'])
                            <li><button type="button" class="dropdown-item" wire:click="$parent.revoke({{ $node->id }})" wire:confirm="{{ __('relays.confirm_revoke') }}">
                                <i class="ri-forbid-line me-2"></i>{{ __('relays.revoke') }}
                            </button></li>
                        @endif
                        <li><button type="button" class="dropdown-item text-danger" wire:click="$parent.delete({{ $node->id }})" wire:confirm="{{ __('relays.confirm_delete') }}">
                            <i class="ri-delete-bin-line me-2"></i>{{ __('common.delete') }}
                        </button></li>
                    @endif
                @endif
            </ul>
        </div>
    @endif
</div>
