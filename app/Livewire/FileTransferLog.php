<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Livewire\Concerns\ManagesLogSelection;
use App\Models\AuditFileTransfer;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileTransferLog extends Component
{
    use AuthorizesConsole, ManagesLogSelection, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $dateFrom = '';

    #[Url(except: '')]
    public string $dateTo = '';

    public int $perPage = 20;

    /**
     * File transfers log is part of the operational log screens (PLAN D4).
     * /livewire/update is reachable directly, so the component guards itself
     * rather than trusting the route it happened to be rendered under.
     */
    public function mount(): void
    {
        $this->authorizeConsole('audit', 'r');
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'dateFrom', 'dateTo');
        $this->resetLogPage();
    }

    protected function visibleLogs(): Builder
    {
        return $this->visibleDeviceLogs(AuditFileTransfer::query());
    }

    protected function query(): Builder
    {
        return $this->visibleLogs()
            ->when($this->search !== '', function (Builder $q) {
                $s = '%'.$this->search.'%';
                $q->where(function (Builder $q) use ($s) {
                    $q->where('rustdesk_id', 'like', $s)
                        ->orWhere('from_peer', 'like', $s)
                        ->orWhere('from_name', 'like', $s)
                        ->orWhere('path', 'like', $s)
                        // Clipboard transfers have no path; their file names are in info.
                        ->orWhere('info', 'like', $s)
                        ->orWhere('ip', 'like', $s);
                });
            })
            ->when($this->dateFrom !== '', fn (Builder $q) => $q->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->dateTo !== '', fn (Builder $q) => $q->whereDate('created_at', '<=', $this->dateTo))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function export(): StreamedResponse
    {
        $rows = $this->query()->limit(10000)->get();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            // Columns are append-only: scripts read them by position.
            fputcsv($out, ['When', 'Device', 'From ID', 'From Name', 'Direction', 'Path', 'Files', 'IP', 'File names']);
            foreach ($rows as $row) {
                fputcsv($out, Csv::row([
                    $row->created_at?->toDateTimeString(),
                    $row->rustdesk_id,
                    $row->from_peer,
                    $row->from_name,
                    $row->direction === 1 ? 'Receive' : 'Send',
                    $row->path,
                    $row->file_count,
                    $row->ip,
                    implode('; ', $row->fileNames()),
                ]));
            }
            fclose($out);
        }, 'file-transfer-log.csv');
    }

    public function render()
    {
        return view('livewire.file-transfer-log', $this->logViewData('transfers', $this->query()->with([
            'controlledDevice' => fn ($q) => $q->visibleTo(auth()->user())->select('rustdesk_id', 'alias'),
        ])));
    }
}
