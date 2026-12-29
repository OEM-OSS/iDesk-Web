<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Livewire\Concerns\ManagesLogSelection;
use App\Models\AlarmLog;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AlarmLogList extends Component
{
    use AuthorizesConsole, ManagesLogSelection, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $dateFrom = '';

    #[Url(except: '')]
    public string $dateTo = '';

    public int $perPage = 20;

    /**
     * Alarms log is part of the operational log screens (PLAN D4).
     * /livewire/update is reachable directly, so the component guards itself
     * rather than trusting the route it happened to be rendered under.
     */
    public function mount(): void
    {
        $this->authorizeConsole('audit', 'r');
    }

    public function updatedType(): void
    {
        $this->resetLogPage();
    }

    public function resetFilters(): void
    {
        $this->reset('search', 'type', 'dateFrom', 'dateTo');
        $this->resetLogPage();
    }

    protected function visibleLogs(): Builder
    {
        return $this->visibleDeviceLogs(AlarmLog::query());
    }

    protected function query(): Builder
    {
        return $this->visibleLogs()
            ->when($this->search !== '', function (Builder $q) {
                $s = '%'.$this->search.'%';
                $q->where(function (Builder $q) use ($s) {
                    $q->where('rustdesk_id', 'like', $s)
                        ->orWhere('info', 'like', $s);
                });
            })
            ->when($this->type !== '', fn (Builder $q) => $q->where('typ', (int) $this->type))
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
            fputcsv($out, ['When', 'Device', 'Type', 'Info', 'Conn ID']);
            foreach ($rows as $row) {
                fputcsv($out, Csv::row([
                    $row->created_at?->toDateTimeString(),
                    $row->rustdesk_id,
                    $row->englishTypeLabel(),
                    $row->info,
                    $row->conn_id,
                ]));
            }
            fclose($out);
        }, 'alarm-log.csv');
    }

    public function render()
    {
        return view('livewire.alarm-log-list', $this->logViewData('alarms', $this->query()->with([
            'controlledDevice' => fn ($q) => $q->visibleTo(auth()->user())->select('rustdesk_id', 'alias'),
        ])) + [
            'types' => AlarmLog::TYPES,
        ]);
    }
}
