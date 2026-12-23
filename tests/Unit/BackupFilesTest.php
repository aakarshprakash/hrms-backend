<?php

namespace Tests\Unit;

use App\Support\Backup\BackupCipher;
use App\Support\Backup\BackupFiles;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class BackupFilesTest extends TestCase
{
    public function test_filename_uses_the_given_day_in_its_own_timezone(): void
    {
        // 20:00 UTC on the 21st is already the 22nd in India.
        $day = CarbonImmutable::parse('2026-12-21 20:00:00', 'UTC')->setTimezone('Asia/Kolkata');

        $this->assertSame('hrms-2026-12-22.sql.gz', BackupFiles::filename('hrms', $day));
        $this->assertSame('hrms-2026-12-22.sql.gz.enc', BackupFiles::filename('hrms', $day, true));
    }

    public function test_expired_keeps_the_last_n_days_and_ignores_other_files(): void
    {
        $files = [
            '.', '..', '.htaccess',
            'hrms-2026-12-22.sql.gz',      // today
            'hrms-2026-12-09.sql.gz',      // 14th day back: kept
            'hrms-2026-12-08.sql.gz',      // 15th day back: expired
            'hrms-2026-11-01.sql.gz.enc',  // old, encrypted: expired
            'hrms-2026-11-01.sql.gz.part', // unfinished run: not ours to judge
            'other-2026-01-01.sql.gz',     // another database
            'hrms_dev-2026-01-01.sql.gz',  // prefix lookalike
            'notes.txt',
        ];

        $expired = BackupFiles::expired($files, 'hrms', CarbonImmutable::parse('2026-12-22 01:59', 'Asia/Kolkata'), 14);

        $this->assertSame(['hrms-2026-12-08.sql.gz', 'hrms-2026-11-01.sql.gz.enc'], $expired);
    }

    public function test_expired_never_deletes_today_even_with_a_zero_setting(): void
    {
        $expired = BackupFiles::expired(['hrms-2026-12-22.sql.gz', 'hrms-2026-12-21.sql.gz'], 'hrms', CarbonImmutable::parse('2026-12-22'), 0);

        $this->assertSame(['hrms-2026-12-21.sql.gz'], $expired);
    }

    public function test_cipher_round_trips_and_rejects_tampering(): void
    {
        $key = base64_encode(random_bytes(32));
        $dir = sys_get_temp_dir().'/bk'.bin2hex(random_bytes(4));
        mkdir($dir);
        $plain = random_bytes(2 * 1048576 + 123); // spans three chunks
        file_put_contents("$dir/a.gz", $plain);

        try {
            (new BackupCipher('base64:'.$key))->encryptFile("$dir/a.gz", "$dir/a.enc");
            (new BackupCipher($key))->decryptFile("$dir/a.enc", "$dir/b.gz");
            $this->assertSame($plain, file_get_contents("$dir/b.gz"));

            // Truncating the last chunk away must fail, not yield a shorter "valid" file.
            $enc = file_get_contents("$dir/a.enc");
            file_put_contents("$dir/cut.enc", substr($enc, 0, 8 + 2 * (4 + 28 + 1048576)));
            $this->expectException(RuntimeException::class);
            (new BackupCipher($key))->decryptFile("$dir/cut.enc", "$dir/c.gz");
        } finally {
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    public function test_cipher_rejects_a_short_key(): void
    {
        $this->expectException(RuntimeException::class);
        new BackupCipher(base64_encode('too short'));
    }
}
