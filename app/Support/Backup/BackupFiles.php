<?php

namespace App\Support\Backup;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Naming and retention for the dated dumps in storage/app/backups.
 * Pure (no filesystem, no DB) so it can be unit tested.
 */
final class BackupFiles
{
    public static function filename(string $database, CarbonInterface $day, bool $encrypted = false): string
    {
        return $database.'-'.$day->format('Y-m-d').'.sql.gz'.($encrypted ? '.enc' : '');
    }

    /**
     * Of $filenames, the backups of $database dated before the last $keepDays
     * days (today counts as one). The date comes from the name, not the mtime,
     * so a copied or touched file is judged by the day it was taken.
     * Files that are not this database's backups are never returned.
     *
     * @param  list<string>  $filenames
     * @return list<string>
     */
    public static function expired(array $filenames, string $database, CarbonInterface $today, int $keepDays): array
    {
        $cutoff = CarbonImmutable::parse($today->format('Y-m-d'))->subDays(max(1, $keepDays) - 1)->format('Y-m-d');
        $pattern = '/^'.preg_quote($database, '/').'-(\d{4}-\d{2}-\d{2})\.sql\.gz(\.enc)?$/';

        return array_values(array_filter($filenames, function (string $name) use ($pattern, $cutoff) {
            // Y-m-d strings compare correctly as plain strings.
            return preg_match($pattern, $name, $m) === 1 && $m[1] < $cutoff;
        }));
    }
}
