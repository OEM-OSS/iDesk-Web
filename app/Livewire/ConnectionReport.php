<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\AuditConnection;
use App\Models\Device;
use App\Support\Csv;
use App\Support\DatabaseSnapshot;
use App\Support\SessionTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;
use Shuchkin\SimpleXLSXGen;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Connection time between who connected and what they connected to, over a
 * date range (PR #173, by @Liaders). Counts the same sessions as the Overview
 * and the connection log's path filter: an attempt that never logged in (no
 * From ID) is not a session.
 */
class ConnectionReport extends Component
{
    use AuthorizesConsole, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    /** The connection log's export cap: a workbook is built in memory. */
    public const EXPORT_LIMIT = 10000;

    public string $dateFrom = '';

    public string $dateTo = '';

    /** @var array<string,string> */
    public array $source = [];

    /** @var array<string,string> */
    public array $target = [];

    public function boot(): void
    {
        $this->authorizeConsole('audit');
    }

    public function mount(): void
    {
        $this->period('this');
    }

    public function period(string $period): void
    {
        $start = $period === 'last' ? now()->subMonthNoOverflow()->startOfMonth() : now()->startOfMonth();
        $this->dateFrom = $start->toDateString();
        $this->dateTo = $start->copy()->endOfMonth()->toDateString();
        $this->resetPage();
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} start inclusive, end exclusive */
    private function bounds(): array
    {
        $this->authorizeConsole('audit');
        // Match the device list: the audit permission alone does not grant
        // access to device owners or reveal their user-group memberships.
        $keys = auth()->user()->is_admin
            ? 'device_group_id,user_id,user_group_id,rustdesk_id'
            : 'device_group_id,rustdesk_id';
        $this->validate([
            'dateFrom' => 'required|date_format:Y-m-d',
            'dateTo' => 'required|date_format:Y-m-d|after_or_equal:dateFrom',
            'source' => 'array:'.$keys,
            'target' => 'array:'.$keys,
            'source.*' => 'nullable|string|max:255',
            'target.*' => 'nullable|string|max:255',
        ]);

        return [
            CarbonImmutable::parse($this->dateFrom)->startOfDay(),
            CarbonImmutable::parse($this->dateTo)->addDay()->startOfDay(),
        ];
    }

    /** Devices this user can see, narrowed by one side's filters. */
    private function devices(array $filters = []): Builder
    {
        $q = Device::query()->visibleTo(auth()->user());
        foreach (['device_group_id', 'user_id', 'rustdesk_id'] as $field) {
            if (filled($filters[$field] ?? null)) {
                $q->where($field, $filters[$field]);
            }
        }
        if (filled($filters['user_group_id'] ?? null)) {
            $q->whereHas('user.groups', fn ($q) => $q->where('user_groups.id', $filters['user_group_id']));
        }

        return $q;
    }

    private function deviceOptions(): Collection
    {
        $devices = $this->devices()
            ->select(['id', 'rustdesk_id', 'alias', 'hostname', 'device_group_id'])
            ->with('group:id,name');
        if (auth()->user()->is_admin) {
            $devices->addSelect('user_id')->with(['user:id,username', 'user.groups:id,name']);
        }

        return $devices->get()->keyBy('rustdesk_id');
    }

    /** Sessions that overlap the period, to visible targets, from the filtered sources. */
    private function query(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        $q = AuditConnection::query()
            ->whereIn('rustdesk_id', $this->devices($this->target)->select('rustdesk_id'))
            ->whereNotNull('from_peer')
            ->where('from_peer', '!=', '')
            ->where('created_at', '<', $end)
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>', $start));
        if (array_filter($this->source, fn ($v) => filled($v)) !== []) {
            $q->whereIn('from_peer', $this->devices($this->source)->select('rustdesk_id'));
        }

        return $q;
    }

    /** Seconds of a completed session inside the period; 0 while it is open. */
    public static function secondsIn(AuditConnection $row, CarbonImmutable $start, CarbonImmutable $end): int
    {
        return $row->closed_at
            ? max(0, min($end->timestamp, $row->closed_at->timestamp) - max($start->timestamp, $row->created_at->timestamp))
            : 0;
    }

    public function export(): StreamedResponse
    {
        [$start, $end] = $this->bounds();
        $rows = $this->exportRows($start, $end);
        $this->skipRender();

        return response()->streamDownload(function () use ($rows, $start, $end) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['From ID', 'From name', 'To ID', 'Started', 'Closed', 'Seconds in period', 'Type', 'Note'], escape: '');
            foreach ($rows as $row) {
                fputcsv($out, Csv::row([
                    $row->from_peer, $row->from_name, $row->rustdesk_id,
                    $row->created_at?->toDateTimeString(), $row->closed_at?->toDateTimeString(),
                    $row->closed_at ? self::secondsIn($row, $start, $end) : '',
                    AuditConnection::englishTypeLabel((int) $row->conn_type), $row->note,
                ]), escape: '');
            }
            fclose($out);
        }, 'connection-report.csv');
    }

    private function exportRows(CarbonImmutable $start, CarbonImmutable $end): iterable
    {
        return $this->query($start, $end)
            ->select(['from_peer', 'from_name', 'rustdesk_id', 'created_at', 'closed_at', 'conn_type', 'note'])
            ->orderBy('created_at')->orderBy('id')->limit(self::EXPORT_LIMIT)->cursor();
    }

    /**
     * Read sessions in start order so overlap accounting only needs the last
     * end time per operator, even when the detail export would be truncated.
     */
    private function reportData(): array
    {
        [$start, $end] = $this->bounds();
        $devices = $this->deviceOptions();
        $canViewOwners = auth()->user()->is_admin;
        $total = $active = $count = $unique = 0;
        $breakdown = $operators = [];
        $time = new SessionTime;
        $rows = $this->query($start, $end)
            ->select(['rustdesk_id', 'from_peer', 'created_at', 'closed_at'])
            ->orderBy('created_at')->orderBy('id');
        foreach ($rows->cursor() as $row) {
            $count++;
            if (! $row->closed_at) {
                $active++;

                continue;
            }
            $seconds = self::secondsIn($row, $start, $end);
            $total += $seconds;
            // Merge overlaps per owner across their devices, else per source device.
            $owner = $canViewOwners ? $devices->get($row->from_peer)?->user : null;
            $operator = $owner ? 'user:'.$owner->id : 'device:'.$row->from_peer;
            $unique += $time->add($operator, max($start->timestamp, $row->created_at->timestamp), min($end->timestamp, $row->closed_at->timestamp));
            $operators[$operator] ??= ['name' => $owner?->username ?? $row->from_peer, 'count' => 0, 'seconds' => 0];
            $operators[$operator]['count']++;
            $operators[$operator]['seconds'] += $seconds;
            $group = $devices->get($row->rustdesk_id)?->group;
            $key = $group?->id ?? 0;
            $breakdown[$key] ??= ['name' => $group?->name ?? __('report.ungrouped'), 'count' => 0, 'seconds' => 0];
            $breakdown[$key]['count']++;
            $breakdown[$key]['seconds'] += $seconds;
        }
        uasort($breakdown, fn ($a, $b) => $b['seconds'] <=> $a['seconds']);
        uasort($operators, fn ($a, $b) => $b['seconds'] <=> $a['seconds']);

        return [
            'devices' => $devices, 'total' => $total, 'active' => $active, 'count' => $count,
            'unique' => $unique, 'breakdown' => $breakdown, 'canViewOwners' => $canViewOwners,
            'start' => $start, 'end' => $end, 'operators' => $operators,
        ];
    }

    public function exportXlsx(): StreamedResponse
    {
        // "\0" makes SimpleXLSXGen store the value as literal text: no formulas,
        // markup or links from client data.
        $text = fn ($value) => "\0".(string) $value;
        $duration = fn (int $seconds) => '<style nf="[h]:mm:ss">'.($seconds / 86400).'</style>';
        $heading = fn (array $cells) => array_map(fn ($cell) => '<b>'.$cell.'</b>', $cells);
        // Keep the full scan narrow and only load notes for the capped sheet.
        // Both reads must see the same session closures. Build the workbook after commit.
        [$data, $sessions] = DatabaseSnapshot::read(function () use ($text, $duration, $heading) {
            $data = $this->reportData();
            $sessions = [$heading(['From ID', 'From name', 'To ID', 'Started', 'Closed', 'Time in period', 'Type', 'Note'])];
            foreach ($this->exportRows($data['start'], $data['end']) as $row) {
                $sessions[] = [$text($row->from_peer), $text($row->from_name), $text($row->rustdesk_id),
                    $row->created_at?->toDateTimeString(), $row->closed_at?->toDateTimeString(),
                    $row->closed_at ? $duration(self::secondsIn($row, $data['start'], $data['end'])) : null,
                    $text(AuditConnection::englishTypeLabel((int) $row->conn_type)), $text($row->note)];
            }

            return [$data, $sessions];
        });
        $this->skipRender();
        $summary = [
            $heading(['Connection report', 'Value']),
            ['From date', $text($this->dateFrom)],
            ['To date (inclusive)', $text($this->dateTo)],
            ['Timezone', $text(config('app.timezone'))],
            ['Source filters', $text(json_encode($this->source, JSON_UNESCAPED_UNICODE))],
            ['Target filters', $text(json_encode($this->target, JSON_UNESCAPED_UNICODE))],
            ['Sessions', $data['count']],
            ['Unfinished sessions (excluded from time totals)', $data['active']],
            ['Total session time', $duration($data['total'])],
            [$data['canViewOwners'] ? 'Time without overlaps per operator' : 'Time without overlaps per source device', $duration($data['unique'])],
            ['Calculation', $text(__('report.help', ['timezone' => config('app.timezone')], 'en'))],
            ['Attribution', $text($data['canViewOwners'] ? __('report.attribution', [], 'en') : __('report.by_device', [], 'en'))],
        ];
        if ($data['count'] > self::EXPORT_LIMIT) {
            $summary[] = ['Sessions sheet', $text('First '.self::EXPORT_LIMIT.' of '.$data['count'].' sessions')];
        }
        $xlsx = SimpleXLSXGen::fromArray($summary, 'Summary')->setColWidth(1, 48)->setColWidth(2, 100)->freezePanes('A2');
        foreach (['breakdown' => 'Target groups', 'operators' => $data['canViewOwners'] ? 'Operators' : 'Source devices'] as $key => $name) {
            $rows = [$heading([$name, 'Completed sessions', 'Total session time'])];
            foreach ($data[$key] as $row) {
                $rows[] = [$text($row['name']), $row['count'], $duration($row['seconds'])];
            }
            $xlsx->addSheet($rows, $name)->setColWidth(1, 40)->setColWidth(2, 22)->setColWidth(3, 24)->freezePanes('A2');
        }
        $xlsx->addSheet($sessions, 'Sessions')->freezePanes('A2')->autoFilter('A1:H'.count($sessions))
            ->setColWidth('A:C', 24)->setColWidth('D:E', 22)->setColWidth('F:G', 22)->setColWidth('H', 60);

        return response()->streamDownload(function () use ($xlsx) {
            echo (string) $xlsx;
        }, 'connection-report.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function render()
    {
        try {
            $data = DatabaseSnapshot::read(function () {
                $data = $this->reportData();
                $data['rows'] = $this->query($data['start'], $data['end'])
                    ->orderByDesc('created_at')->orderByDesc('id')->paginate(25, total: $data['count']);

                return $data;
            });
        } catch (ValidationException $e) {
            // Mid-edit dates (the end before the start): show the field error
            // over an empty report rather than failing the render.
            $this->setErrorBag($e->validator->errors());
            $now = CarbonImmutable::now();
            $data = [
                'devices' => $this->deviceOptions(), 'canViewOwners' => auth()->user()->is_admin,
                'total' => 0, 'active' => 0, 'count' => 0, 'unique' => 0, 'breakdown' => [], 'operators' => [],
                'start' => $now, 'end' => $now, 'rows' => new LengthAwarePaginator([], 0, 25),
            ];
        }

        return view('livewire.connection-report', $data);
    }
}
