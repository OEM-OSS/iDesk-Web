<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\AuditConnection;
use App\Models\Device;
use App\Models\RelaySession;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ConnectionLog extends Component
{
    use AuthorizesConsole, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    public const TYPES = AuditConnection::TYPE_LABELS;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $dateFrom = '';

    #[Url(except: '')]
    public string $dateTo = '';

    /** relay, direct, lan, unknown, or '' for all (issue #130). */
    #[Url(except: '')]
    public string $path = '';

    #[Url(except: '')]
    public string $relayNode = '';

    public int $perPage = 20;

    /**
     * Connections log is part of the operational log screens (PLAN D4).
     * /livewire/update is reachable directly, so the component guards itself
     * rather than trusting the route it happened to be rendered under.
     */
    public function mount(): void
    {
        $this->authorizeConsole('audit', 'r');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatedDateTo(): void
    {
        $this->resetPage();
    }

    public function updatedPath(): void
    {
        $this->resetPage();
    }

    public function updatedRelayNode(): void
    {
        $this->resetPage();
    }

    public function updatedPerPage(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'dateFrom', 'dateTo', 'path', 'relayNode');
        $this->resetPage();
    }

    private function visibleConnections(): Builder
    {
        $this->authorizeConsole('audit');
        $user = auth()->user();

        return AuditConnection::query()
            ->when(! $user->seesAllDevices(), fn (Builder $q) => $q->whereIn(
                'rustdesk_id',
                Device::query()->visibleTo($user)->select('rustdesk_id')
            ));
    }

    protected function query(): Builder
    {
        return $this->visibleConnections()
            ->when($this->search !== '', function (Builder $q) {
                $s = '%'.$this->search.'%';
                $q->where(function (Builder $q) use ($s) {
                    $q->where('rustdesk_id', 'like', $s)
                        ->orWhere('from_peer', 'like', $s)
                        ->orWhere('from_name', 'like', $s)
                        ->orWhere('ip', 'like', $s)
                        ->orWhere('note', 'like', $s);
                });
            })
            ->when($this->dateFrom !== '', fn (Builder $q) => $q->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->dateTo !== '', fn (Builder $q) => $q->whereDate('created_at', '<=', $this->dateTo))
            ->when($this->path !== '', fn (Builder $q) => AuditConnection::whereTransport($q, $this->path))
            ->when($this->relayNode !== '', function (Builder $query) {
                if ($this->relayNode === 'unknown') {
                    $query->where(fn (Builder $q) => $q->where('path', 'relay')->orWhereNotNull('relay_session_id'))
                        ->whereDoesntHave('relaySession', fn (Builder $q) => $q->whereNotNull('relay_node_id'));
                } else {
                    $id = filter_var($this->relayNode, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    $query->whereHas('relaySession', fn (Builder $q) => $q->where('relay_node_id', $id ?: 0));
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function export(): StreamedResponse
    {
        $rows = $this->query()->with(['noteUser', 'relaySession'])->limit(10000)->get();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['When', 'Controlled Device', 'From ID', 'From Name', 'Type', 'Path', 'Relayed Bytes', 'IP', 'Closed At', 'Duration (s)', 'Note', 'Note By', 'Relay Node ID', 'Relay Node']);
            foreach ($rows as $row) {
                fputcsv($out, Csv::row([
                    $row->created_at?->toDateTimeString(),
                    $row->rustdesk_id,
                    $row->from_peer,
                    $row->from_name,
                    AuditConnection::englishTypeLabel((int) $row->conn_type),
                    $row->transport() ?? '',
                    $row->relaySession?->bytes ?? '',
                    $row->ip,
                    $row->closed_at?->toDateTimeString() ?? 'active',
                    $row->closed_at ? $row->created_at->diffInSeconds($row->closed_at) : '',
                    $row->note,
                    $row->noteUser?->username,
                    $row->relaySession?->relay_node_id,
                    $row->relaySession?->relay_node_name,
                ]));
            }
            fclose($out);
        }, 'connection-log.csv');
    }

    public function render()
    {
        // A log reader can see historical names for their devices, never the full admin inventory.
        $lastSessions = RelaySession::query()->selectRaw('MAX(id)')
            ->whereIn('id', $this->visibleConnections()->select('relay_session_id')->whereNotNull('relay_session_id'))
            ->whereNotNull('relay_node_id')->groupBy('relay_node_id');

        return view('livewire.connection-log', [
            'relayNodes' => RelaySession::query()->whereIn('id', $lastSessions)
                ->orderBy('relay_node_name')->pluck('relay_node_name', 'relay_node_id'),
            'connections' => $this->query()->with([
                'noteUser', 'relaySession',
                'controlledDevice' => fn ($q) => $q->visibleTo(auth()->user())->select('rustdesk_id', 'alias'),
            ])->paginate($this->perPage),
        ]);
    }
}
