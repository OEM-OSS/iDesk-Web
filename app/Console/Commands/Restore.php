<?php

namespace App\Console\Commands;

use App\Models\ConsoleAudit;
use App\Services\Backups\BackupCipher;
use App\Services\Backups\BackupService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Restore an archive written by idesk:backup or its predecessor. Replaces every data table
 * and stages the server files for the next container start.
 */
class Restore extends Command
{
    protected $signature = 'idesk:restore
        {backup : A file name in the backup directory, or a path to an archive}
        {--passphrase-file= : Read the archive key from a file}
        {--ask-passphrase : Prompt for the archive key instead of using the configured key}
        {--dry-run : Authenticate and count rows without changing the installation}
        {--force : Do not ask for confirmation}';

    protected $aliases = ['cortendesk:restore'];

    protected $description = 'Restore the database, settings and server files from a backup archive';

    public function handle(BackupService $backups): int
    {
        $arg = (string) $this->argument('backup');
        $path = is_file($arg) ? realpath($arg) : $backups->path(basename($arg));

        if (! $path) {
            $this->error("No backup found at {$arg}.");

            return self::FAILURE;
        }

        try {
            $passphrase = null;
            if (BackupCipher::encrypted($path)) {
                $file = $this->option('passphrase-file');
                if ($file !== null) {
                    $passphrase = BackupCipher::readKeyFile($file);
                } elseif ($this->option('ask-passphrase') || ($this->input->isInteractive() && BackupCipher::configuredKey() === null)) {
                    $passphrase = $this->secret('Backup passphrase', false);
                    if (! is_string($passphrase) || $passphrase === '') {
                        $this->error('A backup key is required.');

                        return self::FAILURE;
                    }
                }
            }
            if ($this->option('dry-run')) {
                $counts = $backups->verify($path, $passphrase);
                $this->info("Verified {$counts['rows']} rows across {$counts['tables']} tables. No changes made.");

                return self::SUCCESS;
            }
            $manifest = $backups->readManifest($path, $passphrase);
        } catch (Throwable) {
            $this->error('Could not verify the backup. Check the archive and its key.');

            return self::FAILURE;
        }

        $source = $manifest['app'] === 'idesk' ? 'iDesk' : 'legacy version';
        $this->line('Backup from '.($manifest['created_at'] ?? '?').', '.$source.' '.($manifest['app_version'] ?? '?').', '.array_sum($manifest['tables']).' rows.');

        if (! $this->option('force') && ! $this->confirm('This replaces every setting, user, device and log in this install. Continue?')) {
            return self::SUCCESS;
        }

        try {
            $result = $backups->restore($path, $passphrase);
        } catch (Throwable) {
            $this->error('Restore failed.');

            return self::FAILURE;
        }

        $this->info("Restored {$result['rows']} rows across {$result['tables']} tables.");
        $warning = "Restored {$result['active_api_tokens']} active API tokens. Review their permissions.";
        $this->warn($warning.' Device shares revoked and pending invitations discarded.');
        try {
            ConsoleAudit::system('backup.restore', $warning, 'backup', basename($path));
        } catch (Throwable) {
            $this->warn('The restore completed but the audit entry could not be saved.');
        }
        if ($result['rekeyed']) {
            $this->line('Encrypted values were re-keyed to this install\'s APP_KEY.');
        }
        foreach ($result['dropped_columns'] as $table => $columns) {
            $this->warn("{$table}: ignored columns this version does not have (".implode(', ', $columns).')');
        }
        if ($result['missing_downloads'] > 0) {
            $this->warn("{$result['missing_downloads']} client installer(s) unavailable. Re-upload them before publishing.");
        }
        if ($result['restart_needed']) {
            $this->warn('Server files staged ('.implode(', ', $result['files']).'). Restart the container to adopt them.');
        }

        return self::SUCCESS;
    }
}
