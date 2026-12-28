<div>
    @if (! $kind && ! $deployment && $errors->any())
        <div class="alert alert-danger" role="alert">
            @foreach ($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    @if (! $migrated)
        <div class="card">
            <div class="card-body rd-empty">
                <span class="rd-empty-icon"><i class="ri-download-cloud-2-line"></i></span>
                <h5 class="rd-empty-title">{{ __('relays.import') }}</h5>
                <p>{{ __('relays.import_help') }}</p>
                @if ($canManage)
                    <button type="button" class="btn btn-primary" wire:click="migrate"
                            wire:confirm="{{ __('relays.confirm_import') }}" wire:loading.attr="disabled">
                        {{ __('relays.import') }}
                    </button>
                @endif
            </div>
        </div>
    @else
        @if ($review)
            <div class="alert alert-warning" role="alert">{{ __('relays.review') }}</div>
        @endif
        @unless ($managed)
            <div class="alert alert-warning" role="alert">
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
        @endunless

        {{-- These actions run on the parent. A child poll must not toggle this guard. --}}
        <div wire:loading.attr="inert" wire:target="issue,revoke,delete,drain,enable,setWeb,scheduling,refreshNodes">
            @livewire(App\Livewire\RelayNodeMonitor::class, ['ids' => $nodes->getCollection()->modelKeys()], key($monitorKey))
        </div>
        @if ($nodes->hasPages())
            {{ $nodes->links() }}
        @endif

        {{-- The polling child never owns the draft or the one-time token. --}}
        @if ($canManage && $deployment)
            @include('relay-nodes.deployment')
        @elseif ($canManage && $kind)
            @include('relay-nodes.form')
        @endif
    @endif
</div>
