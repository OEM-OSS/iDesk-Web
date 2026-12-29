<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\ConsoleAudit;
use App\Models\RelayNode;
use App\Models\Setting;
use App\Services\RelayDeployment;
use App\Services\RelayLimits;
use App\Services\RelayNodeManager as Nodes;
use App\Services\RelayNodeMigration;
use App\Services\RelayNodeValidation;
use App\Services\RelayPool;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class RelayNodeManager extends Component
{
    use AuthorizesConsole, WithPagination;

    protected string $paginationTheme = 'bootstrap';

    #[Locked]
    public ?int $editingId = null;

    #[Locked]
    public ?int $deploymentId = null;

    #[Locked]
    public ?string $kind = null;

    public array $form = [];

    public bool $confirmed = false;

    #[Locked]
    public int $refreshSequence = 0;

    // Only the issuing response sees the full token. Never hydrate it into a Livewire snapshot.
    private ?string $issuedToken = null;

    public function mount(): void
    {
        $this->authorizeConsole('setting');
    }

    public function refreshNodes(): void
    {
        $this->authorizeConsole('setting');
        $this->refreshSequence++;
    }

    public function migrate(): void
    {
        $this->authorizeConsole('setting', 'rw');
        abort_if(app(RelayPool::class)->migrated(), 409);
        app(RelayNodeMigration::class)->migrate();
        ConsoleAudit::record('relay.migrate', 'Imported the previous relay settings');
    }

    public function takeOver(int $version): void
    {
        $this->authorizeWrite();
        $pool = app(RelayPool::class);
        $this->validate(['confirmed' => 'accepted'], ['confirmed.accepted' => __('relays.review_first')]);
        $this->confirmed = false;
        if ($pool->managed() || $version !== (int) $pool->summary()['version']) {
            $this->addError('confirmed', __('relays.changed'));

            return;
        }
        $pool->takeOver($version);
        ConsoleAudit::record('relay.take-over', 'Enabled the reviewed relay pool');
    }

    public function newNode(bool $legacy = false): void
    {
        $this->authorizeWrite();
        $this->closePanel();
        $this->kind = $legacy ? 'legacy' : 'managed';
        $this->form = [
            'name' => '', 'region' => '', 'relay_group' => 'default', 'note' => '',
            'sort_order' => (int) RelayNode::max('sort_order') + 1,
            'advertise_host' => '', 'advertise_port' => 21117,
            'listen_host' => '0.0.0.0', 'listen_port' => 21117,
            'probe_host' => '', 'probe_port' => null, 'ws_url' => '',
            'native_enabled' => true, 'native_ws_enabled' => false,
            'capacity_mbps' => null, 'capacity_pairs' => null,
            'warn_pct' => 80, 'recover_pct' => 70, 'wss_probe_enabled' => false,
            'limits' => RelayLimits::DEFAULTS,
        ];
    }

    public function edit(int $id): void
    {
        $this->authorizeWrite();
        $this->closePanel();
        $node = RelayNode::findOrFail($id);
        $this->editingId = $id;
        $this->kind = $node->kind;
        $this->form = $node->only([
            'name', 'region', 'relay_group', 'note', 'sort_order',
            'advertise_host', 'advertise_port', 'listen_host', 'listen_port',
            'probe_host', 'probe_port', 'ws_url', 'native_enabled', 'native_ws_enabled',
            'capacity_mbps', 'capacity_pairs', 'warn_pct', 'recover_pct', 'wss_probe_enabled',
        ]);
        $this->form['limits'] = array_replace(RelayLimits::DEFAULTS, $node->limits ?? []);
    }

    public function closePanel(): void
    {
        $this->reset('form', 'kind', 'editingId', 'deploymentId', 'confirmed');
        $this->issuedToken = null;
        $this->resetValidation();
    }

    public function save(): void
    {
        $this->authorizeWrite();
        $node = $this->editingId ? RelayNode::findOrFail($this->editingId) : null;
        abort_if($this->kind === null || ($node && $node->kind !== $this->kind), 409);
        $data = $this->validatedForm();
        $manager = app(Nodes::class);
        if ($node) {
            $manager->update($node, $data);
            $this->audit('update', $node);
        } elseif ($this->kind === 'legacy') {
            $node = $manager->createLegacy($data);
            $this->audit('create', $node);
        } else {
            [$node, $token] = $manager->create($data);
            $this->audit('create', $node);
        }
        $this->closePanel();
        if (isset($token)) {
            $this->deploymentId = $node->id;
            $this->issuedToken = $token;
        }
    }

    private function validatedForm(): array
    {
        foreach ($this->form as $key => $value) {
            if (is_string($value)) {
                $this->form[$key] = trim($value) === '' ? null : trim($value);
            }
        }
        $rules = [
            'form.name' => 'required|string|max:100',
            'form.region' => 'nullable|string|max:64',
            'form.relay_group' => 'required|string|max:64',
            'form.note' => 'nullable|string|max:4096',
            'form.sort_order' => 'required|integer|between:0,2147483647',
            'form.advertise_host' => 'required|string|max:255',
            'form.advertise_port' => 'required|integer|between:1,65535',
            'form.probe_host' => 'nullable|string|max:255',
            'form.probe_port' => 'nullable|integer|between:1,65535',
            'form.ws_url' => 'required_if:form.wss_probe_enabled,true,1|nullable|string|max:2048',
            'form.wss_probe_enabled' => 'required|boolean',
            'form.native_enabled' => 'required|boolean',
            'form.native_ws_enabled' => 'required|boolean',
        ];
        if ($this->kind === 'managed') {
            $rules['form.listen_host'] = 'nullable|ip';
            $rules['form.listen_port'] = 'required|integer|between:1,65533';
        }
        if ($this->kind !== 'legacy') {
            $rules['form.capacity_mbps'] = 'nullable|integer|between:1,2147483647';
            $rules['form.capacity_pairs'] = 'nullable|integer|between:1,2147483647';
            $rules['form.warn_pct'] = 'required|integer|between:2,100';
            $rules['form.recover_pct'] = 'required|integer|between:1,99|lt:form.warn_pct';
            foreach (RelayLimits::RULES as $key => $rule) {
                $rules['form.limits.'.$key] = $rule;
            }
        }

        $labels = [];
        foreach ($this->fields() as $key => $label) {
            $labels['form.'.$key] = $label;
        }

        return RelayNodeValidation::normalize($this->validate($rules, [], $labels)['form']);
    }

    private function fields(): array
    {
        return [
            'name' => __('relays.name'), 'region' => __('relays.region'),
            'relay_group' => __('relays.relay_group'), 'sort_order' => __('relays.sort_order'),
            'advertise_host' => __('relays.advertise_host'), 'advertise_port' => __('relays.advertise_port'),
            'listen_host' => __('relays.listen_host'), 'listen_port' => __('relays.listen_port'),
            'probe_host' => __('relays.probe_host'), 'probe_port' => __('relays.probe_port'),
            'ws_url' => __('relays.ws_url'), 'note' => __('common.note'),
            'wss_probe_enabled' => __('relays.wss_probe_enabled'),
            'capacity_mbps' => __('relays.capacity_mbps'), 'capacity_pairs' => __('relays.capacity_pairs'),
            'warn_pct' => __('relays.warn_pct'), 'recover_pct' => __('relays.recover_pct'),
            'native_enabled' => __('relays.native_enabled'), 'native_ws_enabled' => __('relays.native_ws_enabled'),
            'limits.single' => __('settings.relay_per_session'), 'limits.total' => __('settings.relay_total'),
            'limits.slowDown' => __('settings.relay_slow_down'), 'limits.slowAfter' => __('settings.relay_slow_after'),
            'limits.slowAbove' => __('settings.relay_slow_above'), 'limits.slowTo' => __('settings.relay_slow_to'),
        ];
    }

    public function enable(int $id, bool $enabled): void
    {
        $this->authorizeWrite();
        $node = RelayNode::findOrFail($id);
        app(Nodes::class)->enable($node, $enabled);
        $this->audit($enabled ? 'enable' : 'disable', $node);
        $this->closePanel();
    }

    public function drain(int $id, bool $draining): void
    {
        $this->authorizeWrite();
        abort_unless(app(RelayPool::class)->managed(), 409);
        $node = RelayNode::findOrFail($id);
        if ($node->draining !== $draining) {
            app(Nodes::class)->drain($node, $draining);
            $this->audit($draining ? 'drain_started' : 'drain_cancelled', $node);
        }
        $this->closePanel();
    }

    public function scheduling(bool $enabled): void
    {
        $this->authorizeWrite();
        abort_unless(app(RelayPool::class)->managed(), 409);
        Setting::put('relay_capacity_scheduling', $enabled ? '1' : '0');
        ConsoleAudit::record('relay.scheduling', $enabled ? 'Enabled capacity scheduling' : 'Disabled capacity scheduling', 'relay_pool');
    }

    public function delete(int $id): void
    {
        $this->authorizeWrite();
        $node = RelayNode::findOrFail($id);
        abort_if($node->kind === 'embedded', 403);
        app(Nodes::class)->delete($node);
        $this->audit('delete', $node);
        $this->closePanel();
        $this->resetPage();
    }

    public function issue(int $id): void
    {
        $this->authorizeWrite();
        $node = RelayNode::findOrFail($id);
        abort_if($node->kind === 'embedded', 403);
        $action = $node->kind === 'legacy' ? 'upgrade' : 'rotate';
        $this->closePanel();
        $this->issuedToken = app(Nodes::class)->issue($node);
        $this->deploymentId = $id;
        $this->audit($action, $node);
    }

    public function revoke(int $id): void
    {
        $this->authorizeWrite();
        $node = RelayNode::where('kind', 'managed')->findOrFail($id);
        app(Nodes::class)->revoke($node);
        $this->audit('revoke', $node);
        $this->closePanel();
    }

    public function deployment(int $id): void
    {
        $this->authorizeWrite();
        $this->closePanel();
        $this->deploymentId = RelayNode::where('kind', 'managed')->findOrFail($id)->id;
    }

    public function setWeb(?int $id): void
    {
        $this->authorizeWrite();
        $node = $id === null ? null : RelayNode::findOrFail($id);
        $target = $node ?? RelayNode::where('node_uid', Setting::get(RelayPool::WEB))->first();
        app(Nodes::class)->setWeb($node);
        $this->audit('web', $target);
        $this->closePanel();
    }

    private function authorizeWrite(): void
    {
        $this->authorizeConsole('setting', 'rw');
        abort_unless(app(RelayPool::class)->migrated(), 409);
    }

    private function audit(string $action, ?RelayNode $node): void
    {
        ConsoleAudit::record('relay.'.$action, $node ? 'Relay '.$node->node_uid : 'Cleared the web relay',
            'relay_node', $node ? (string) $node->id : null);
    }

    public function render()
    {
        $this->authorizeConsole('setting');
        $pool = app(RelayPool::class);
        $canManage = $this->consoleAllows('setting', 'rw');
        $deployment = $canManage && $this->deploymentId
            ? RelayNode::with('credential:id,relay_node_id,generation,token_prefix,revoked_at')->where('kind', 'managed')->find($this->deploymentId)
            : null;
        $migrated = $pool->migrated();
        $managed = $pool->managed();
        $summary = $migrated ? $pool->summary() : null;
        $generator = app(RelayDeployment::class);
        $templates = $deployment ? $generator->templates($deployment, $this->issuedToken) : null;

        $nodes = RelayNode::with('credential:id,relay_node_id,generation,revoked_at')
            ->orderBy('sort_order')->orderBy('id')->paginate(20);

        // Parent actions must invalidate the child even for edits in the same second.
        // Keep telemetry and credential material out of the component key.
        $monitorKey = 'relay-monitor-'.hash('sha256', json_encode([
            $this->refreshSequence, $managed, $canManage, $this->consoleAllows('audit'), $this->consoleAllows('audit', 'rw'),
            $summary['scheduling'] ?? false, $summary['legacy_hbbs'] ?? false,
            $summary['version'] ?? null, $summary['applied_version'] ?? null,
            $summary['probes'] ?? [], $summary['probe_degraded'] ?? false, $summary['web_node_uid'] ?? null,
            $nodes->getCollection()->map(fn (RelayNode $node) => [
                $node->only(['id', 'updated_at', 'enabled', 'draining', 'kind', 'config_version', 'applied_version',
                    'name', 'region', 'relay_group', 'note', 'sort_order', 'capacity_mbps', 'capacity_pairs',
                    'warn_pct', 'recover_pct', 'wss_probe_enabled']),
                $node->credential?->generation, $node->credential?->revoked_at,
            ]),
        ], JSON_THROW_ON_ERROR));

        return view('livewire.relay-node-manager', [
            'canManage' => $canManage,
            'monitorKey' => $monitorKey,
            'migrated' => $migrated,
            'managed' => $managed,
            'review' => filled(Setting::get('relay_migration_review')),
            'summary' => $summary,
            'kinds' => ['legacy' => __('relays.legacy'), 'managed' => __('relays.managed'), 'embedded' => __('relays.embedded')],
            'fields' => $this->fields(),
            'publishCount' => $migrated && ! $managed ? count($pool->published()['nodes']) : null,
            'nodes' => $nodes,
            'deployment' => $deployment,
            'command' => $deployment && $this->issuedToken ? $generator->command($deployment) : ($templates['bash'] ?? null),
            'templates' => $templates,
            'issuedToken' => $deployment ? $this->issuedToken : null,
        ]);
    }
}
