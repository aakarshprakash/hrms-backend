<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupCipher;
use App\Support\Backup\BackupFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Dumps the default MySQL/MariaDB connection with mysqldump into
 * storage/app/backups/{db}-YYYY-MM-DD.sql.gz (optionally .enc), verifies it,
 * then prunes old dumps. Restore steps: see backup:decrypt and the README notes.
 */
class BackupDatabase extends Command
{
    protected $signature = 'backup:database';

    protected $description = 'Write a dated, gzipped mysqldump of the database to storage/app/backups and prune old ones';

    private const CHUNK = 1048576;

    public function handle(): int
    {
        $parts = [];

        try {
            $connection = DB::connection();
            $config = $connection->getConfig();

            if (! in_array($config['driver'] ?? null, ['mysql', 'mariadb'], true)) {
                throw new RuntimeException('backup:database only supports MySQL/MariaDB; the default connection is '.($config['driver'] ?? 'unknown').'.');
            }

            $database = $connection->getDatabaseName();
            $dir = self::directory();
            $today = Carbon::now(config('backup.timezone'));
            $encrypt = (bool) config('backup.encrypt');
            // Fail on a bad key before spending minutes on the dump.
            $cipher = $encrypt ? new BackupCipher(config('backup.encryption_key')) : null;

            $final = $dir.'/'.BackupFiles::filename($database, $today, $encrypt);
            $gz = $dir.'/'.BackupFiles::filename($database, $today).'.part';
            $parts = [$gz, $final.'.part'];
            array_map(fn ($p) => is_file($p) && unlink($p), $parts);

            $this->dump($config, $database, $gz);
            $this->verify($gz);

            if ($cipher) {
                $cipher->encryptFile($gz, $final.'.part');
                unlink($gz);
                $gz = $final.'.part';
            }

            if (! rename($gz, $final)) {
                throw new RuntimeException("Could not move the finished backup into place at {$final}.");
            }
            @chmod($final, 0600); // the whole database: owner only

            $deleted = $this->prune($dir, $database, $today);
            $size = round(filesize($final) / 1048576, 2);
            Log::info('Database backup written', ['file' => $final, 'size_mb' => $size, 'pruned' => $deleted]);
            $this->info("Backup written: {$final} ({$size} MB). Pruned ".count($deleted).' old backup(s).');

            return self::SUCCESS;
        } catch (Throwable $e) {
            array_map(fn ($p) => is_file($p) && @unlink($p), $parts);
            Log::error('Database backup failed', ['error' => $e->getMessage()]);
            $this->error('Backup failed: '.$e->getMessage());
            $this->notifyFailure($e->getMessage());

            return self::FAILURE;
        }
    }

    public static function directory(): string
    {
        $dir = storage_path('app/backups');

        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}.");
        }

        // Defense in depth: storage/ is not under the web root, but if a host
        // ever serves it, Apache must still refuse these files.
        $htaccess = $dir.'/.htaccess';
        if (! is_file($htaccess)) {
            file_put_contents($htaccess, "Require all denied\n");
        }

        return $dir;
    }

    /** Streams mysqldump stdout through gzip into $target; the password goes via a 0600 option file. */
    private function dump(array $config, string $database, string $target): void
    {
        $binary = (string) config('backup.mysqldump_path');
        $probe = Process::run([$binary, '--version']);

        if ($probe->failed()) {
            throw new RuntimeException("mysqldump not found or not runnable at '{$binary}'. Install it or set BACKUP_MYSQLDUMP_PATH (on cPanel usually /usr/bin/mysqldump). No backup was written.");
        }

        $optionFile = $this->writeOptionFile($config);
        $errorFile = tempnam(sys_get_temp_dir(), 'bkerr');

        try {
            $command = [
                $binary,
                '--defaults-extra-file='.$optionFile, // must be the first option
                '--single-transaction',
                '--quick',
                '--routines',
                '--no-tablespaces',
                '--default-character-set='.($config['charset'] ?? 'utf8mb4'),
                $database,
            ];

            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']], $pipes);

            if (! is_resource($process)) {
                throw new RuntimeException("Could not start mysqldump at '{$binary}'.");
            }

            fclose($pipes[0]);
            $gz = gzopen($target, 'wb6');

            if ($gz === false) {
                fclose($pipes[1]);
                proc_close($process);

                throw new RuntimeException("Cannot write {$target}.");
            }

            $writeFailed = false;
            while (! feof($pipes[1])) {
                $chunk = fread($pipes[1], self::CHUNK);
                if ($chunk !== false && $chunk !== '' && gzwrite($gz, $chunk) === false) {
                    $writeFailed = true;
                    break;
                }
            }

            fclose($pipes[1]);
            $gzClosed = gzclose($gz);
            $exit = proc_close($process);

            if ($writeFailed || ! $gzClosed) {
                throw new RuntimeException('Writing the compressed dump failed (disk full?).');
            }

            if ($exit !== 0) {
                $stderr = trim((string) file_get_contents($errorFile));

                throw new RuntimeException("mysqldump exited with code {$exit}: ".mb_substr($stderr, 0, 500));
            }
        } finally {
            @unlink($optionFile);
            @unlink($errorFile);
        }
    }

    private function writeOptionFile(array $config): string
    {
        $quote = fn ($v) => '"'.addcslashes((string) $v, "\\\"").'"';
        $lines = ['[client]', 'user='.$quote($config['username'] ?? '')];
        $lines[] = 'password='.$quote($config['password'] ?? '');

        if (! empty($config['unix_socket'])) {
            $lines[] = 'socket='.$quote($config['unix_socket']);
        } else {
            $lines[] = 'host='.$quote($config['host'] ?? '127.0.0.1');
            $lines[] = 'port='.(int) ($config['port'] ?? 3306);
        }

        $file = tempnam(sys_get_temp_dir(), 'bkcnf');
        chmod($file, 0600); // before the password is written

        if (file_put_contents($file, implode("\n", $lines)."\n") === false) {
            @unlink($file);

            throw new RuntimeException('Could not write the temporary mysqldump option file.');
        }

        return $file;
    }

    /** Non-empty, a valid gzip, and ends with mysqldump's "-- Dump completed" footer. */
    private function verify(string $file): void
    {
        clearstatcache(true, $file);

        if (! is_file($file) || filesize($file) === 0) {
            throw new RuntimeException('The dump file is empty.');
        }

        $gz = gzopen($file, 'rb');
        $tail = '';

        while ($gz && ! gzeof($gz)) {
            $chunk = gzread($gz, self::CHUNK);
            if ($chunk === false) {
                break;
            }
            $tail = substr($tail.$chunk, -512);
        }

        $gz && gzclose($gz);

        if (! str_contains($tail, '-- Dump completed')) {
            throw new RuntimeException('The dump is incomplete: the "-- Dump completed" footer is missing.');
        }
    }

    /** @return list<string> */
    private function prune(string $dir, string $database, Carbon $today): array
    {
        $expired = BackupFiles::expired(scandir($dir) ?: [], $database, $today, (int) config('backup.keep_days', 14));

        foreach ($expired as $name) {
            if (! @unlink($dir.'/'.$name)) {
                Log::warning('Could not delete old backup', ['file' => $name]);
            }
        }

        return $expired;
    }

    private function notifyFailure(string $error): void
    {
        $to = config('backup.notify_email');

        if (! $to) {
            return;
        }

        try {
            Mail::raw(
                'The nightly database backup for '.config('app.name').' ('.config('app.url').") failed at ".now()->toDateTimeString()." UTC.\n\n{$error}\n\nSee storage/logs for details.",
                fn ($m) => $m->to($to)->subject('[Backup failed] '.config('app.name')),
            );
        } catch (Throwable $e) {
            Log::warning('Backup failure email could not be sent', ['error' => $e->getMessage()]);
        }
    }
}
