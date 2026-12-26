<?php

namespace App\Services\Backups;

use RuntimeException;

/** The destination changed since the listing. It is no longer safe to retry. */
final class RemoteConflict extends RuntimeException {}
