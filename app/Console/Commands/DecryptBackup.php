<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupCipher;
use Illuminate\Console\Command;
use Throwable;

/**
 * Turns a .sql.gz.enc backup back into .sql.gz. Works on any machine with this
 * code and the BACKUP_ENCRYPTION_KEY (APP_KEY is not involved).
 */
class DecryptBackup extends Command
{
    protected $signature = 'backup:decrypt
        {file : Path to the .sql.gz.enc backup}
        {--output= : Where to write the .sql.gz (default: same path without .enc)}
        {--key= : Base64 key; defaults to BACKUP_ENCRYPTION_KEY}';

    protected $description = 'Decrypt an encrypted database backup (.sql.gz.enc) to .sql.gz';

    public function handle(): int
    {
        $source = (string) $this->argument('file');
        $target = $this->option('output') ?: preg_replace('/\.enc$/', '', $source);

        if ($target === $source) {
            $this->error('Give --output: the input does not end in .enc.');

            return self::FAILURE;
        }

        if (file_exists($target)) {
            $this->error("{$target} already exists; move it away or pass --output.");

            return self::FAILURE;
        }

        try {
            (new BackupCipher($this->option('key') ?: config('backup.encryption_key')))->decryptFile($source, $target);
        } catch (Throwable $e) {
            // Never leave a half-written file behind (the target did not exist before).
            if (is_file($target)) {
                @unlink($target);
            }
            $this->error('Decrypt failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Decrypted to {$target}. Restore with: gunzip < {$target} | mysql -u USER -p DATABASE");

        return self::SUCCESS;
    }
}
