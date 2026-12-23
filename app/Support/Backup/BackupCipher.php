<?php

namespace App\Support\Backup;

use RuntimeException;

/**
 * Streams a file through AES-256-GCM in 1 MiB chunks, so a large dump never
 * has to fit in memory. File layout:
 *
 *   "PNXBAK1\n" then per chunk: [4-byte big-endian length][12-byte nonce][16-byte tag][ciphertext]
 *
 * Each chunk's tag also covers its index and a "last chunk" flag, so chunks
 * cannot be reordered, dropped or the file truncated without decrypt failing.
 * The key is a 32-byte value given as base64 (optionally "base64:" prefixed),
 * e.g. from `openssl rand -base64 32`.
 */
final class BackupCipher
{
    private const MAGIC = "PNXBAK1\n";

    private const CHUNK = 1048576;

    private const NONCE = 12;

    private const TAG = 16;

    private string $key;

    public function __construct(?string $key)
    {
        $raw = base64_decode(preg_replace('/^base64:/', '', trim((string) $key)), true);

        if ($raw === false || strlen($raw) !== 32) {
            throw new RuntimeException('BACKUP_ENCRYPTION_KEY must be 32 random bytes in base64 (generate one with: openssl rand -base64 32).');
        }

        $this->key = $raw;
    }

    public function encryptFile(string $source, string $target): void
    {
        [$in, $out] = $this->open($source, $target);

        try {
            $this->write($out, self::MAGIC);
            $index = 0;
            $current = (string) fread($in, self::CHUNK);

            while (true) {
                $next = (string) fread($in, self::CHUNK);
                $last = $next === '';
                $nonce = random_bytes(self::NONCE);
                $tag = '';
                $cipher = openssl_encrypt($current, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $nonce, $tag, $this->aad($index, $last), self::TAG);

                if ($cipher === false) {
                    throw new RuntimeException('Encryption failed: '.openssl_error_string());
                }

                $this->write($out, pack('N', strlen($cipher)).$nonce.$tag.$cipher);

                if ($last) {
                    return;
                }

                $current = $next;
                $index++;
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    public function decryptFile(string $source, string $target): void
    {
        [$in, $out] = $this->open($source, $target);

        try {
            if (fread($in, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new RuntimeException('Not a PeopleNex encrypted backup (bad header).');
            }

            $index = 0;
            $frame = $this->readFrame($in);

            if ($frame === null) {
                throw new RuntimeException('Encrypted backup is empty or truncated.');
            }

            while ($frame !== null) {
                $next = $this->readFrame($in);
                [$nonce, $tag, $cipher] = $frame;
                $plain = openssl_decrypt($cipher, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $nonce, $tag, $this->aad($index, $next === null));

                if ($plain === false) {
                    throw new RuntimeException("Decryption failed at chunk {$index}: wrong key, or the file is damaged or truncated.");
                }

                $this->write($out, $plain);
                $frame = $next;
                $index++;
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /** @return array{0: string, 1: string, 2: string}|null */
    private function readFrame($in): ?array
    {
        $head = fread($in, 4);

        if ($head === '' || $head === false) {
            return null;
        }

        $length = strlen($head) === 4 ? unpack('N', $head)[1] : -1;
        $body = $length >= 0 && $length <= self::CHUNK ? (string) fread($in, self::NONCE + self::TAG + $length) : '';

        if (strlen($body) !== self::NONCE + self::TAG + $length) {
            throw new RuntimeException('Encrypted backup is truncated or damaged.');
        }

        return [substr($body, 0, self::NONCE), substr($body, self::NONCE, self::TAG), substr($body, self::NONCE + self::TAG)];
    }

    private function aad(int $index, bool $last): string
    {
        return self::MAGIC.pack('N', $index).($last ? "\x01" : "\x00");
    }

    /** @return array{0: resource, 1: resource} */
    private function open(string $source, string $target): array
    {
        $in = @fopen($source, 'rb');

        if ($in === false) {
            throw new RuntimeException("Cannot read {$source}.");
        }

        $out = @fopen($target, 'xb');

        if ($out === false) {
            fclose($in);

            throw new RuntimeException("Cannot create {$target} (does it already exist?).");
        }

        return [$in, $out];
    }

    private function write($out, string $bytes): void
    {
        if (fwrite($out, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Write failed (disk full?).');
        }
    }
}
