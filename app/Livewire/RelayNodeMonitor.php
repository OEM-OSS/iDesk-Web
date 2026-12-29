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

    public function boot(): void
    {
        $this->authorizeConsole('setting');
    }

    public function mount(array $ids): void
    {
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
        $fingerprint = RelayNodeManager::fingerprint();
        $statuses = $nodes->keyBy('id')->map(function (RelayNode $node) use ($health, $summary, $fingerprint) {
            $state = $health->status($node, $summary);
            $legacy = $node->kind === 'legacy';
            $embeddedOff = $node->kind === 'embedded' && ! config('idesk.embedded_hbbr');
            $authorized = $node->credential && ! $node->credential->revoked_at;
            $synced = $node->applied_version === $node->config_version && $fingerprint
                && $node->key_fingerprint === $fingerprint && ! $node->last_error;

            // Presentation only. Each row belongs to exactly one filter on this page.
            $filter = match (true) {
                $node->draining => 'draining',
                ! $node->enabled || $embeddedOff => 'disabled',
                $state['tcp'] !== '1', $state['wss'] === 'down',
                ! $legacy && (! $authorized || ! $synced || ! $node->registered_at
                    || in_array($state['heartbeat'], ['delayed', 'timeout'], true)) => 'attention',
                in_array($state['load_band'], ['high', 'saturated'], true) => 'busy',
                default => 'normal',
            };

            return $state + [
                'filter' => $filter, 'embedded_off' => $embeddedOff, 'authorized' => $authorized,
                'synced' => $synced, 'web_default' => strtolower($node->node_uid) === strtolower((string) $summary['web_node_uid']),
            ];
        });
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
            'fingerprint' => $fingerprint,
            'counts' => $statuses->countBy('filter'),
            'canManage' => $this->consoleAllows('setting', 'rw'),
            'canViewLogs' => $this->consoleAllows('audit'),
            'traffic' => app(RelayTraffic::class)->totals(),
            'selected' => $selected,
            'trend' => $selected ? app(RelayRuntime::class)->trend($selected) : [],
            'canAudit' => $canAudit,
            'events' => $events,
            'deliveries' => $deliveries,
        ]);
    }
}
