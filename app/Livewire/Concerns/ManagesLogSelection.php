<?php

namespace App\Livewire\Concerns;

use App\Console\Commands\PruneLogs;
use App\Models\AuditConnection;
use App\Models\ConsoleAudit;
use App\Models\Device;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;

trait ManagesLogSelection
{
    /** @var list<string> */
    public array $selected = [];

    #[Locked]
    public string $actionResult = '';

    /** Only the user's access scope, without toolbar filters or pagination. */
    abstract protected function visibleLogs(): Builder;

    /** The same filtered, ordered query as the list and CSV export. */
    abstract protected function query(): Builder;

    protected function visibleDeviceLogs(Builder $logs): Builder
    {
        $this->authorizeConsole('audit');
        $user = auth()->user();

        return $logs->when(! $user->seesAllDevices(), fn (Builder $query) => $query->whereIn(
            'rustdesk_id',
            Device::query()->visibleTo($user)->select('rustdesk_id')
        ));
    }

    public function updatedSearch(): void
    {
        $this->resetLogPage();
    }

    public function updatedDateFrom(): void
    {
        $this->resetLogPage();
    }

    public function updatedDateTo(): void
    {
        $this->resetLogPage();
    }

    public function updatedPerPage(): void
    {
        $this->perPage = max(1, min(100, $this->perPage));
        $this->resetLogPage();
    }

    public function updatedPaginators($page, $pageName): void
    {
        $this->clearSelection();
    }

    public function updatedSelected(): void
    {
        $this->actionResult = '';
    }

    public function clearSelection(): void
    {
        $this->selected = [];
        $this->actionResult = '';
    }

    protected function resetLogPage(): void
    {
        $this->resetPage();
        $this->clearSelection();
    }

    /** @return list<string> */
    private function selectableIds(Collection $rows): array
    {
        // Filter AFTER pagination: active connections still occupy rows on screen.
        return $rows->reject(fn ($row) => $row instanceof AuditConnection && $row->closed_at === null)
            ->map(fn ($row) => (string) $row->getKey())->values()->all();
    }

    /** @return list<string> */
    private function currentPageIds(): array
    {
        $query = $this->query()->withoutEagerLoads();
        $columns = $query->getModel() instanceof AuditConnection ? ['id', 'closed_at'] : ['id'];

        return $this->selectableIds($query->simplePaginate($this->perPage, $columns)->getCollection());
    }

    /** Treat every checkbox value as untrusted, including nested arrays and booleans. */
    private function checkedIds(array $eligible): array
    {
        $requested = [];
        foreach ($this->selected as $id) {
            if ((is_int($id) || is_string($id)) && preg_match('/\A[1-9][0-9]*\z/', (string) $id)) {
                $requested[(string) $id] = true;
            }
        }

        return array_values(array_filter($eligible, fn ($id) => isset($requested[$id])));
    }

    protected function logViewData(string $key, Builder $query): array
    {
        $page = $query->paginate($this->perPage);
        $canManage = $this->consoleAllows('audit', 'rw');
        $ids = $canManage ? $this->selectableIds($page->getCollection()) : [];
        $this->selected = $this->checkedIds($ids);

        return [
            $key => $page,
            'canManageLogs' => $canManage,
            'hasSelectableLogs' => $ids !== [],
            'allPageSelected' => $ids !== [] && count($ids) === count($this->selected),
        ];
    }

    public function toggleSelectAll(): void
    {
        $this->authorizeConsole('audit', 'rw');
        $ids = $this->currentPageIds();
        $this->selected = count($this->checkedIds($ids)) === count($ids) ? [] : $ids;
        $this->actionResult = '';
    }

    private function deletableLogs(): Builder
    {
        $query = $this->visibleLogs();

        return $query->getModel() instanceof AuditConnection ? $query->whereNotNull('closed_at') : $query;
    }

    public function deleteSelected(): void
    {
        $this->authorizeConsole('audit', 'rw');
        $ids = $this->checkedIds($this->currentPageIds());
        $query = $this->deletableLogs();
        $table = $query->getModel()->getTable();
        $deleted = $ids === [] ? 0 : $query->whereKey($ids)->delete();
        if ($deleted > 0) {
            ConsoleAudit::record('logs.delete', "Deleted {$deleted} selected rows from {$table}", 'logs', $table);
        }

        $this->finishLogAction($deleted, $deleted > 0 && $query->getModel() instanceof ConsoleAudit);
    }

    public function clearAll(): void
    {
        $this->authorizeConsole('audit', 'rw');
        $query = $this->deletableLogs();
        $table = $query->getModel()->getTable();
        // Bound the operation even when the log keeps receiving new entries.
        $lastId = (clone $query)->max('id');
        $deleted = $lastId === null ? 0 : PruneLogs::deleteInBatches($query->where('id', '<=', $lastId)->toBase());

        // Record AFTER deletion so clearing the audit trail retains this action.
        ConsoleAudit::record('logs.clear', "Cleared {$deleted} visible rows from {$table}", 'logs', $table);
        $this->finishLogAction($deleted, $query->getModel() instanceof ConsoleAudit);
    }

    private function finishLogAction(int $deleted, bool $auditRetained): void
    {
        $this->resetLogPage();
        $this->actionResult = $auditRetained
            ? __('logs.deleted_audit', ['count' => $deleted])
            : __('logs.deleted', ['count' => $deleted]);
    }
}
