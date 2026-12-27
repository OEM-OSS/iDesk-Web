<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\ConsoleAudit;
use App\Models\NotificationDelivery;
use App\Models\RelayNode;
use App\Services\RelayHealth;
use App\Services\RelayNodeManager;
use App\Services\RelayPool;
use App\Services\RelayRuntime;
use App\Services\RelayTraffic;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** A separate poll target keeps the edit form and one-time token out of refreshes. */
class RelayNodeMonitor extends Component
{
    use AuthorizesConsole;

    #[Locked]
    public array $ids = [];

    #[Locked]
    public ?int $selectedId = null;

    public function mount(array $ids): void
    {
        $this->authorizeConsole('setting');
        $this->ids = $ids;
    }

    public function details(int $id): void
    {
        $this->authorizeConsole('setting');
        abort_unless(in_array($id, $this->ids, true), 404);
        $this->selectedId = $this->selectedId === $id ? null : $id;
    }

    public function render()
    {
        $this->authorizeConsole('setting');
        $pool = app(RelayPool::class);
        $managed = $pool->managed();
        $summary = $pool->summary();
        $health = app(RelayHealth::class);
        $nodes = RelayNode::with('credential')->whereKey($this->ids)
            ->orderBy('sort_order')->orderBy('id')->get();
        $statuses = $nodes->mapWithKeys(fn (RelayNode $node) => [$node->id => $health->status($node, $summary)]);
        $selected = $nodes->firstWhere('id', $this->selectedId);
        $canAudit = $this->consoleAllows('audit', 'rw');
        $events = $deliveries = [];
        if ($selected && $canAudit) {
            $events = ConsoleAudit::where('target_type', 'relay_node')
                ->where('target_id', (string) $selected->id)->orderByDesc('id')->limit(8)
                ->get(['action', 'created_at', 'summary']);
            $deliveries = NotificationDelivery::where('subject', 'like', 'relay:'.strtolower($selected->node_uid).':%')
                ->orderByDesc('id')->limit(5)->get(['event', 'status', 'created_at']);
        }

        return view('livewire.relay-node-monitor', [
            'managed' => $managed,
            'summary' => $summary,
            'nodes' => $nodes,
            'statuses' => $statuses,
            'fingerprint' => RelayNodeManager::fingerprint(),
            'traffic' => app(RelayTraffic::class)->totals(),
            'selected' => $selected,
            'trend' => $selected ? app(RelayRuntime::class)->trend($selected) : [],
            'canAudit' => $canAudit,
            'events' => $events,
            'deliveries' => $deliveries,
        ]);
    }
}
