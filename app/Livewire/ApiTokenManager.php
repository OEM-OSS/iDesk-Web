<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\AddressBook;
use App\Models\ApiToken;
use App\Models\ConsoleAudit;
use App\Services\DeviceAddressBooks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * Settings → API Tokens: create scoped admin-api tokens (permission matrix),
 * list them with last-used, and revoke. The plaintext is shown exactly once.
 */
class ApiTokenManager extends Component
{
    use AuthorizesConsole;

    public bool $showModal = false;

    public string $name = '';

    /** Optional lifetime in days; blank = never expires. */
    public ?int $expiresDays = null;

    /** @var array<string,string> resource => none|r|rw */
    public array $permissions = [];

    /** Shared address books the token may only add entries to (#151). */
    public array $addBooks = [];

    /** Plaintext token surfaced once immediately after creation. */
    private ?string $plaintext = null;

    public function boot(): void
    {
        $this->authorizeConsole('token', 'r');
    }

    public function mount(): void
    {
        $this->resetForm();
    }

    public function create(): void
    {
        $this->authorizeConsole('token', 'rw');

        $this->resetForm();
        $this->plaintext = null;
        $this->showModal = true;
    }

    public function save(): void
    {
        $this->authorizeConsole('token', 'rw');

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'expiresDays' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'permissions' => ['array'],
            'permissions.*' => [Rule::in(ApiToken::LEVELS)],
            'addBooks' => ['array'],
            'addBooks.*' => ['integer'],
        ]);

        $this->plaintext = DB::transaction(function (): string {
            $actor = $this->lockConsoleIssuer('token');
            $permissions = ApiToken::clampToCreator($actor, $this->permissions);
            if (! collect($permissions)->contains(fn ($level) => $level !== 'none')
                && ApiToken::clampAddBooks($actor, $this->addBooks) === []) {
                throw ValidationException::withMessages(['permissions' => __('messages.grant_one_permission')]);
            }

            [$token, $plain] = ApiToken::issue(
                $actor,
                $this->name,
                $permissions,
                $this->expiresDays ? now()->addDays($this->expiresDays) : null,
                $this->addBooks,
            );
            ConsoleAudit::record('api-token.create', 'Created API token '.$token->name, 'api_token', (string) $token->id, $actor);

            return $plain;
        }, 3);
        $this->showModal = false;
        $this->reset('name', 'expiresDays', 'addBooks');
        $this->resetPermissions();
    }

    private function managedTokens(): Builder
    {
        $actor = auth()->user();

        return ApiToken::query()->when(! $actor->is_admin, fn ($q) => $q->where('user_id', $actor->id));
    }

    public function revoke(int $id): void
    {
        $this->authorizeConsole('token', 'rw');

        $token = $this->managedTokens()->find($id);
        if (! $token) {
            return;
        }

        $name = $token->name;
        $token->delete();

        ConsoleAudit::record('api-token.revoke', 'Revoked API token '.$name, 'api_token', (string) $id);
    }

    public function dismissPlaintext(): void
    {
        $this->plaintext = null;
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->reset('name', 'expiresDays', 'addBooks');
        $this->resetPermissions();
        $this->resetValidation();
    }

    private function resetPermissions(): void
    {
        $this->permissions = array_fill_keys(ApiToken::RESOURCES, 'none');
    }

    public function render()
    {
        $tokens = $this->managedTokens()->with('user')->orderByDesc('created_at')->get();

        return view('livewire.api-token-manager', [
            'plaintext' => $this->plaintext,
            'tokens' => $tokens,
            'resources' => ApiToken::RESOURCES,
            'levels' => ApiToken::LEVELS,
            // Only shared books, and only for someone who may manage them (ApiToken::clampAddBooks).
            'sharedBooks' => $this->showModal && auth()->user()->consoleAllows('address_book', 'rw')
                ? DeviceAddressBooks::writableBooks(auth()->user())->where('is_personal', false)->values()
                : collect(),
            'bookNames' => AddressBook::query()->visibleTo(auth()->user())
                ->whereIn('id', $tokens->flatMap(fn (ApiToken $t) => $t->address_book_add ?? [])->unique()->all())
                ->pluck('name', 'id'),
        ]);
    }
}
