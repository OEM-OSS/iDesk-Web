<div>
    <div class="card">

        {{-- Toolbar --}}
        <div class="rd-toolbar">
            <div class="rd-toolbar-search">
                <div class="input-group">
                    <span class="input-group-text"><i class="ri-search-line"></i></span>
                    <input type="search" autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" class="form-control" placeholder="{{ \App\Support\SearchHint::placeholder(__('logs.search_device_id_from_ip')) }}"
                           wire:model.live.debounce.300ms="search">
                </div>
            </div>
            <input type="date" class="form-control rd-toolbar-filter" wire:model.live="dateFrom" aria-label="{{ __('logs.from_date') }}">
            <input type="date" class="form-control rd-toolbar-filter" wire:model.live="dateTo" aria-label="{{ __('logs.to_date') }}">
            <select class="form-select rd-toolbar-filter" wire:model.live="path" aria-label="{{ __('logs.conn_path') }}">
                <option value="">{{ __('logs.all_paths') }}</option>
                <option value="relay">{{ __('logs.path_relay') }}</option>
                <option value="direct">{{ __('logs.path_direct') }}</option>
                <option value="lan">{{ __('logs.path_lan') }}</option>
                <option value="unknown">{{ __('logs.path_unknown') }}</option>
            </select>
            <select class="form-select rd-toolbar-filter" wire:model.live="relayNode" aria-label="{{ __('relays.node') }}">
                <option value="">{{ __('relays.all_nodes') }}</option>
                <option value="unknown">{{ __('relays.unattributed') }}</option>
                @foreach ($relayNodes as $id => $name)
                    <option value="{{ $id }}">{{ $name }} · #{{ $id }}</option>
                @endforeach
                @if ($relayNode !== '' && $relayNode !== 'unknown' && ! $relayNodes->has($relayNode))
                    <option value="{{ $relayNode }}">{{ __('relays.node') }} #{{ $relayNode }}</option>
                @endif
            </select>
            <select class="form-select rd-toolbar-narrow" wire:model.live="perPage" aria-label="{{ __('logs.rows_per_page') }}">
                <option value="20">20</option>
                <option value="50">50</option>
                <option value="100">100</option>
            </select>
            @include('logs.actions', ['clearConfirmation' => __('logs.clear_connections_confirm')])
        </div>

        @include('logs.selection')

        {{-- Desktop table (md and up) --}}
        <div class="table-responsive d-none d-md-block">
            <table class="table table-hover table-centered mb-0">
                <thead>
                <tr>
                    @include('logs.select-page')
                    <th>{{ __('logs.when') }}</th>
                    <th>{{ __('logs.controlled_device') }}</th>
                    <th>{{ __('common.from') }}</th>
                    <th>{{ __('common.type') }}</th>
                    <th>{{ __('logs.conn_path') }}</th>
                    <th>{{ __('common.ip') }}</th>
                    <th>{{ __('logs.duration') }}</th>
                    <th>{{ __('common.note') }}</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($connections as $conn)
                    <tr wire:key="c{{ $conn->id }}">
                        @if ($canManageLogs)
                            <td class="rd-selcol">
                                @include('logs.select-row', ['logId' => $conn->closed_at !== null ? $conn->id : null])
                            </td>
                        @endif
                        <td>
                            <span title="{{ $conn->created_at }}">{{ $conn->created_at?->diffForHumans() }}</span>
                        </td>
                        <td><span class="fw-semibold">{{ $conn->rustdesk_id }}</span>
                            @if (filled($conn->controlledDevice?->alias))
                                <span class="rd-cell-sub">{{ $conn->controlledDevice->alias }}</span>
                            @endif
                        </td>
                        <td>
                            <span class="rd-cell-title">{{ $conn->from_peer ?: '—' }}</span>
                            <span class="rd-cell-sub">{{ $conn->from_name }}</span>
                        </td>
                        <td>
                            <x-conn-type :type="$conn->conn_type" icon/>
                        </td>
                        <td>
                            <x-conn-path :conn="$conn"/>
                            @if ($conn->transport() === 'relay')
                                <span class="rd-cell-sub">{{ $conn->relaySession?->relay_node_name ?? __('relays.unattributed') }}</span>
                            @endif
                        </td>
                        <td class="rd-mono text-nowrap">{{ $conn->ip ?: '—' }}</td>
                        <td>
                            @if ($conn->closed_at)
                                <span title="{{ __('logs.closed_time', ['time' => $conn->closed_at]) }}">
                                    {{ $conn->closed_at->shortAbsoluteDiffForHumans($conn->created_at, 2) }}
                                </span>
                            @else
                                <span class="badge bg-success-subtle text-success"><i class="rd-dot"></i>{{ __('common.active') }}</span>
                            @endif
                        </td>
                        <td class="rd-conn-note">
                            @if ($conn->note)
                                <span class="rd-cell-sub text-truncate" title="{{ $conn->note }}">{{ $conn->note }}</span>
                                @if ($conn->noteUser)
                                    <span class="rd-cell-sub">{{ $conn->noteUser->username }}</span>
                                @endif
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $canManageLogs ? 9 : 8 }}" class="rd-empty-cell">
                            <div class="rd-empty">
                                <div class="rd-empty-icon"><i class="ri-remote-control-line"></i></div>
                                <p class="rd-empty-title">{{ __('logs.no_connections_match_your_filters') }}</p>
                                <p class="rd-empty-text">{{ __('logs.sessions_appear_here_as_soon') }}</p>
                                <button type="button" class="btn btn-sm btn-outline-light" wire:click="resetFilters">{{ __('common.clear_filters') }}</button>
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>

        {{-- Mobile card list (below md) --}}
        <div class="d-md-none rd-cardlist">
            @forelse ($connections as $conn)
                <div class="rd-mini" wire:key="mc{{ $conn->id }}">
                    <div class="rd-mini-head">
                        @include('logs.select-row', ['logId' => $conn->closed_at !== null ? $conn->id : null])
                        <div class="min-width-0 flex-grow-1">
                            <span class="rd-mini-title">{{ $conn->rustdesk_id }}</span>
                            @if (filled($conn->controlledDevice?->alias))
                                <span class="rd-cell-sub">{{ $conn->controlledDevice->alias }}</span>
                            @endif
                            <span class="rd-mini-sub">
                                {{ __('logs.from_peer', ['peer' => $conn->from_peer ?: '—']) }}@if ($conn->from_name) ({{ $conn->from_name }})@endif
                            </span>
                        </div>
                        @if ($conn->closed_at)
                            <span class="badge bg-secondary-subtle text-secondary">
                                {{ $conn->closed_at->shortAbsoluteDiffForHumans($conn->created_at, 2) }}
                            </span>
                        @else
                            <span class="badge bg-success-subtle text-success"><i class="rd-dot"></i>{{ __('common.active') }}</span>
                        @endif
                    </div>
                    <div class="rd-mini-foot">
                        <x-conn-type :type="$conn->conn_type"/>
                        <x-conn-path :conn="$conn" hide-unknown/>
                        @if ($conn->transport() === 'relay')
                            <span class="rd-mini-sub">{{ $conn->relaySession?->relay_node_name ?? __('relays.unattributed') }}</span>
                        @endif
                        <span class="rd-mini-sub text-end">
                            {{ $conn->ip ?: '—' }} · {{ $conn->created_at?->diffForHumans(short: true) }}
                        </span>
                    </div>
                    @if ($conn->note)
                        {{-- One line: .rd-conn-note-full keeps newlines, so template whitespace would show. --}}
                        <div class="rd-mini-sub rd-conn-note-full"><i class="ri-sticky-note-line"></i> {{ $conn->note }}@if ($conn->noteUser) · {{ $conn->noteUser->username }}@endif</div>
                    @endif
                </div>
            @empty
                <div class="rd-empty">
                    <div class="rd-empty-icon"><i class="ri-remote-control-line"></i></div>
                    <p class="rd-empty-title">{{ __('logs.no_connections_match_your_filters') }}</p>
                    <p class="rd-empty-text">{{ __('logs.sessions_appear_here_as_soon') }}</p>
                    <button type="button" class="btn btn-sm btn-outline-light" wire:click="resetFilters">{{ __('common.clear_filters') }}</button>
                </div>
            @endforelse
        </div>

        <div class="rd-tablefoot">
            <span>{{ __('common.showing_from_to_of_total', ['from' => $connections->firstItem() ?? 0, 'to' => $connections->lastItem() ?? 0, 'total' => $connections->total()]) }}</span>
            {{ $connections->links() }}
        </div>
    </div>
</div>
