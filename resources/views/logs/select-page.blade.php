@if ($canManageLogs)
    <th class="rd-selcol" scope="col">
        <input type="checkbox" class="form-check-input" wire:click="toggleSelectAll"
               wire:key="log-page-{{ (int) $allPageSelected }}"
               @checked($allPageSelected) @disabled(! $hasSelectableLogs)
               aria-label="{{ __('logs.select_page') }}" title="{{ __('logs.select_page') }}">
    </th>
@endif
