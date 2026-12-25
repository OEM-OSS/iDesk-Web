<?php

namespace App\Services\Backups;

use RuntimeException;

/** A queued removal has no remote size to compare with the local record. */
final class RemoteSizeUnknown extends RuntimeException {}
