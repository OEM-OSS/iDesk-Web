<?php

namespace App\Services\Backups;

/**
 * Somewhere off the box a finished backup is copied to. Every method throws a
 * RuntimeException with an operator-readable message on failure; nothing here
 * retries, the scheduler runs again tomorrow and the local copy is kept.
 */
interface RemoteTarget
{
    /** Create a copy, or retry an interrupted upload of the specified size. */
    public function put(string $localPath, string $name, ?int $partialSize = null): void;

    /**
     * The files present at the target, directory prefix stripped, with their
     * size in bytes, or null where the target does not say.
     *
     * @return array<string, int|null>
     */
    public function list(): array;

    public function delete(string $name): void;

    /** Prove the credentials and location work; returns a one-line summary. */
    public function test(): string;

    /** For log lines and the UI: "S3 bucket backups" / "FTP host:21". */
    public function label(): string;
}
