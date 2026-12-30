<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Mail\UserInvitation;
use App\Models\ConsoleAudit;
use App\Models\Invitation;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\MailSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * Users → Invitations (PLAN D1): invite by email, watch what is outstanding,
 * resend or revoke. The accept URL is always shown for copy/paste so a console
 * whose relay is broken (or unconfigured) can still onboard people.
 */
class InvitationManager extends Component
{
    use AuthorizesConsole;

    public bool $showModal = false;

    public string $email = '';

    public string $username = '';

    public string $name = '';

    public bool $is_admin = false;

    /** @var array<int,int> */
    public array $user_group_ids = [];

    /** @var array<int,int> */
    public array $device_group_ids = [];

    /** Accept URL surfaced once after create/resend (the token is unrecoverable). */
    private ?string $inviteUrl = null;

    public string $inviteFor = '';

    /** Whether the last create/resend actually reached the relay. */
    public bool $mailSent = false;

    public function boot(): void
    {
        $this->authorizeConsole('user', 'rw');
    }

    public function create(): void
    {
        $this->authorizeConsole('user', 'rw');

        $this->resetForm();
        $this->inviteUrl = null;
        $this->showModal = true;
    }

    public function save(): void
    {
        $this->authorizeConsole('user', 'rw');

        [$invitation, $plain] = DB::transaction(fn () => $this->issueLocked(), 3);
        $this->deliver($invitation, $plain);
        $this->showModal = false;
        $this->resetForm();
    }

    private function issueLocked(): array
    {
        $actor = $this->lockConsoleIssuer('user');
        $validated = $this->validate([
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('users', 'email'),
                User::emailFree(),
            ],
            'username' => [
                'required', 'string', 'max:255',
                Rule::unique('users', 'username'),
                User::usernameFree(),
            ],
            'name' => ['nullable', 'string', 'max:255'],
            'is_admin' => ['boolean'],
            'user_group_ids' => ['array'],
            'user_group_ids.*' => [Rule::exists('user_groups', 'id')],
            'device_group_ids' => ['array'],
            'device_group_ids.*' => [Rule::exists('device_groups', 'id')],
        ], [
            'email.unique' => __('messages.invite_email_taken'),
            'username.unique' => __('messages.invite_username_taken'),
        ]);
        $this->checkPendingEmail($validated['email']);
        $this->checkPendingUsername($validated['username']);

        // Same escalation guards as UserList::save (PLAN D4): a delegated
        // user-manager may not invite an administrator, and may not pre-grant a
        // device group they cannot see themselves — an invitation is just a
        // deferred user creation and must not be a way around either rule.
        if (! $actor->is_admin) {
            $validated['is_admin'] = false;
            $validated['device_group_ids'] = array_intersect(
                array_map('intval', $validated['device_group_ids'] ?? []), $actor->accessibleDeviceGroupIds(),
            );
            // User groups carry folder grants of their own, so they need the
            // same clamp — otherwise "invite them into Finance staff" hands out
            // exactly what the line above refuses.
            $validated['user_group_ids'] = UserGroup::grantableIds($actor, $validated['user_group_ids'] ?? []);
        }

        [$invitation, $plain] = Invitation::issue($validated, $actor);

        ConsoleAudit::record(
            'user.invite',
            'Invited '.$invitation->email.' as '.$invitation->username.($invitation->is_admin ? ' (administrator)' : ''),
            'invitation',
            (string) $invitation->id,
            $actor,
        );

        return [$invitation, $plain];
    }

    /**
     * Re-send an invitation.
     *
     * The old token cannot be recovered (only its hash is stored), so this
     * mints a new one and pushes the expiry out — the previous link stops
     * working the moment this runs.
     */
    public function resend(int $id): void
    {
        $this->authorizeConsole('user', 'rw');
        $this->resetValidation();

        $issued = DB::transaction(function () use ($id) {
            $actor = $this->lockConsoleIssuer('user');
            $invitation = Invitation::whereKey($id)->whereNull('accepted_at')->lockForUpdate()->first();
            if (! $invitation) {
                return null;
            }

            $this->guardInvitation($invitation, $actor);
            if (User::emailTaken($invitation->email)) {
                throw ValidationException::withMessages(['email' => __('messages.invite_email_taken')]);
            }
            $this->checkPendingEmail($invitation->email, $invitation->id);
            if (User::usernameTaken($invitation->username)) {
                throw ValidationException::withMessages(['username' => __('messages.invite_username_taken')]);
            }
            $this->checkPendingUsername($invitation->username, $invitation->id);
            $plain = $invitation->rotate($actor);
            ConsoleAudit::record(
                'user.invite-resend',
                'Re-sent the invitation for '.$invitation->email,
                'invitation',
                (string) $invitation->id,
                $actor,
            );

            return [$invitation, $plain];
        }, 3);

        if ($issued) {
            $this->deliver(...$issued);
        }
    }

    private function checkPendingEmail(string $email, ?int $except = null): void
    {
        if (Invitation::live()->whereRaw('LOWER(email) = LOWER(?)', [$email])
            ->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['email' => __('messages.invite_email_taken')]);
        }
    }

    private function checkPendingUsername(string $username, ?int $except = null): void
    {
        if (Invitation::live()->whereRaw('LOWER(username) = LOWER(?)', [$username])
            ->when($except, fn ($q) => $q->whereKeyNot($except))->exists()) {
            throw ValidationException::withMessages(['username' => __('messages.invite_username_taken')]);
        }
    }

    public function revoke(int $id): void
    {
        $this->authorizeConsole('user', 'rw');

        $revoked = DB::transaction(function () use ($id) {
            $actor = $this->lockConsoleIssuer('user');
            $invitation = Invitation::whereKey($id)->whereNull('accepted_at')->lockForUpdate()->first();
            if (! $invitation) {
                return null;
            }

            $this->guardInvitation($invitation, $actor);
            if (Invitation::whereKey($invitation->id)->whereNull('accepted_at')->delete() !== 1) {
                return null;
            }

            ConsoleAudit::record('user.invite-revoke', 'Revoked the invitation for '.$invitation->email,
                'invitation', (string) $invitation->id, $actor);

            return $invitation->email;
        }, 3);

        if ($this->inviteFor === $revoked) {
            $this->dismissLink();
        }
    }

    public function dismissLink(): void
    {
        $this->inviteUrl = null;
        $this->inviteFor = '';
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->resetForm();
    }

    /**
     * Guard an EXISTING invitation against a delegated user-manager (PLAN D4).
     *
     * resend() re-mints the accept token and puts the URL on the actor's own
     * screen, so being allowed to resend an invitation is equivalent to being
     * allowed to become the account it creates: an administrator invitation
     * issued by a super-admin would otherwise be a one-click promotion. The test
     * is therefore "could this actor have created this invitation themselves?",
     * which is exactly what save() clamps to. revoke() gets the same guard so
     * one delegate cannot quietly cancel an administrator's onboarding.
     */
    private function guardInvitation(Invitation $invitation, User $actor): void
    {
        abort_unless($this->mayManage($invitation, $actor), 403);
    }

    /** @see guardInvitation — the same question, asked without aborting. */
    private function mayManage(Invitation $invitation, User $actor): bool
    {
        if ($actor->is_admin) {
            return true;
        }

        if ($invitation->is_admin) {
            return false;
        }

        $deviceGroupIds = array_map('intval', $invitation->device_group_ids ?? []);
        if ($deviceGroupIds && array_diff($deviceGroupIds, $actor->accessibleDeviceGroupIds()) !== []) {
            return false;
        }

        $userGroupIds = array_map('intval', $invitation->user_group_ids ?? []);

        return array_diff($userGroupIds, UserGroup::grantableIds($actor, $userGroupIds)) === [];
    }

    /** Mail the link if we can, and surface it either way. */
    private function deliver(Invitation $invitation, string $plain): void
    {
        $url = route('invite.show', $plain);

        $this->mailSent = app(MailSettings::class)->send(
            new UserInvitation($invitation, $url, auth()->user()?->displayName() ?? __('messages.an_administrator')),
            $invitation->email,
        );

        $this->inviteUrl = $url;
        $this->inviteFor = $invitation->email;
    }

    private function resetForm(): void
    {
        $this->reset('email', 'username', 'name', 'is_admin', 'user_group_ids', 'device_group_ids');
        $this->resetValidation();
    }

    public function render()
    {
        $invitations = Invitation::with('inviter')
            ->whereNull('accepted_at')
            ->orderByDesc('created_at')
            ->get();

        return view('livewire.invitation-manager', [
            'inviteUrl' => $this->inviteUrl,
            'invitations' => $invitations,
            // Rows a delegated user-manager may not resend or revoke still show
            // (so "that address already has a pending invitation" makes sense),
            // but without the actions — the guard in resend()/revoke() is the
            // authority, this only keeps the screen honest.
            'manageableIds' => $invitations->filter(fn ($row) => $this->mayManage($row, auth()->user()))->pluck('id')->all(),
            'userGroups' => $this->grantableUserGroups(),
            'deviceGroups' => $this->grantableDeviceGroups(),
            'mailEnabled' => app(MailSettings::class)->isEnabled(),
        ]);
    }
}
