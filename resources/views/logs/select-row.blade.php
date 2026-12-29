@if ($canManageLogs && $logId !== null)
    <input type="checkbox" class="form-check-input rd-log-check flex-shrink-0 m-0" value="{{ $logId }}"
           wire:model.live="selected" aria-label="{{ __('logs.select_row', ['id' => $logId]) }}">
@endif
