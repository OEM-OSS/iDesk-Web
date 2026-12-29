@if ($canManageLogs && ($selected !== [] || $actionResult !== ''))
    <div class="rd-toolbar rd-log-selection fs-13" wire:key="log-selection">
        @if ($selected !== [])
            <span class="fw-semibold">{{ __('common.count_selected', ['count' => count($selected)]) }}</span>
            <button type="button" class="btn btn-sm btn-outline-danger" wire:click="deleteSelected"
                    wire:key="log-delete-{{ count($selected) }}"
                    wire:confirm="{{ __('logs.delete_selected_confirm', ['count' => count($selected)]) }}"
                    wire:loading.attr="disabled">
                <i class="ri-delete-bin-line" aria-hidden="true"></i>{{ __('logs.delete_selected') }}
            </button>
            <button type="button" class="btn btn-sm btn-outline-light" wire:click="clearSelection" wire:loading.attr="disabled">
                {{ __('logs.clear_selection') }}
            </button>
        @endif
        @if ($actionResult !== '')
            <span class="text-success" role="status"><i class="ri-check-line me-1" aria-hidden="true"></i>{{ $actionResult }}</span>
        @endif
    </div>
@endif
