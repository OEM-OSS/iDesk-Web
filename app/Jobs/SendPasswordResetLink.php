<?php

namespace App\Jobs;

use App\Http\Controllers\PasswordResetController;

final class SendPasswordResetLink
{
    private bool $handled = false;

    public function __construct(
        private readonly string $login,
        private readonly ?string $ip,
    ) {}

    public function handle(PasswordResetController $controller): void
    {
        if ($this->handled) {
            return;
        }

        $this->handled = true;
        $controller->sendRequestedLink($this->login, $this->ip);
    }
}
