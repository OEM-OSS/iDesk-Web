<div class="rd-toolbar-actions rd-log-actions">
    <button type="button" class="btn btn-outline-light" wire:click="resetFilters">{{ __('common.reset') }}</button>
    @if ($canManageLogs)
        <button type="button" class="btn btn-outline-danger" wire:click="clearAll"
                wire:confirm="{{ $clearConfirmation }}" wire:loading.attr="disabled">
            <i class="ri-delete-bin-line" aria-hidden="true"></i>{{ __('logs.clear') }}
        </button>
    @endif
    <button type="button" class="btn btn-primary" wire:click="export">
        <i class="ri-download-2-line" aria-hidden="true"></i>{{ __('common.export_csv') }}
    </button>
</div>
