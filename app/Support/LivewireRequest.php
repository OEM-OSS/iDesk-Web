<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Identify a Livewire component round-trip the way Livewire itself does: by
 * the route name, which always ends in `livewire.update` (Livewire 4 names
 * its default route `default-livewire.update`; custom registrations keep the
 * suffix).
 *
 * The transport serves the enrollment wizards too (#18). RequireTwoFactor
 * and RequireEmailAddress defer their decision until Livewire has verified
 * each snapshot and resolved its page route. Keep their persistent middleware
 * registration in AppServiceProvider in sync with this endpoint check.
 *
 * A literal `livewire/*` path check does NOT work and never fired: Livewire 4
 * serves its routes under a per-release hashed prefix (`/livewire-<hash>/…`).
 * Match the route name, not the path — the name is the contract Livewire's own
 * route discovery relies on (HandleRequests::findUpdateRoute).
 */
class LivewireRequest
{
    public static function isComponentUpdate(Request $request): bool
    {
        return (bool) $request->route()?->named('*livewire.update');
    }
}
