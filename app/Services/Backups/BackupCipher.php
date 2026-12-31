<?php

namespace App\Services\Backups;

use RuntimeException;
use SensitiveParameter;

final class BackupCipher
{
    public const FORMAT = 2;

    private const MAGIC = 'IDESKBK2';
    private const CHUNK = 65536;
    private const OPS = 3;
    private const MEMORY = 67108864;

    public static function configuredKey(): ?string
    {
        $path = (string) config('idesk.backup_key_file');
        if ($path !== '') {
            return self::readKeyFile($path);
        }

        // Read at runtime so config:cache never serializes the passphrase.
        $key = getenv('IDESK_BACKUP_PASSPHRASE');
        if ($key === false) {
            $key = $_ENV['IDESK_BACKUP_PASSPHRASE'] ?? '';
        }

        if (! is_string($key) || ($key !== '' && trim($key) === '')) {
            throw new RuntimeException('Invalid backup passphrase.');
        }

        return $key === '' ? null : $key;
    }

    public static function readKeyFile(string $path): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Backup key file is unavailable.');
        }
        $key = @file_get_contents($path, false, null, 0, 65537);
        if ($key === false || strlen($key) > 65536 || trim($key) === '') {
            throw new RuntimeException('Invalid backup key file.');
        }

        return trim($key);
    }

    public static function encrypted(string $path): bool
    {
        return @file_get_contents($path, false, null, 0, strlen(self::MAGIC)) === self::MAGIC;
    }

    public static function requireKey(#[SensitiveParameter] ?string $key): string
    {
        $key = $key === null || $key === '' ? self::configuredKey() : $key;
        if ($key === null || trim($key) === '') {
            throw new RuntimeException('A backup key is required.');
        }

        return $key;
    }

    public static function assertUploadAllowed(string $path, string $name): void
    {
        if (str_ends_with($name, '.json')) {
            throw new RuntimeException('Backup metadata must remain local.');
        }
        if (config('idesk.backup_require_encryption')) {
            if (! str_ends_with($name, '.tar.enc')) {
                throw new RuntimeException('Off-site backups require encryption.');
            }
            // A renamed tar or a forged header must not bypass the upload policy.
            try {
                self::decrypt($path, null, self::requireKey(null));
            } catch (\Throwable) {
                // A rotated key must not prevent later archives from being sent.
                throw new RemoteConflict('Cannot authenticate this archive for upload.');
            }
        }
    }

    private static function prefix(): string
    {
        // Fixed KDF profile. Never let an untrusted archive choose memory or CPU costs.
        return self::MAGIC.pack('CCNN', self::FORMAT, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13, self::OPS, self::MEMORY);
    }

    private static function derive(#[SensitiveParameter] string $passphrase, string $salt): string
    {
        return sodium_crypto_pwhash(
            SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
            $passphrase, $salt, self::OPS, self::MEMORY, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13,
        );
    }

    public static function encrypt(string $source, string $target, #[SensitiveParameter] string $passphrase): void
    {
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $key = self::derive($passphrase, $salt);
        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        } finally {
            sodium_memzero($key);
        }
        $aad = self::prefix().$salt.$header;
        $input = fopen($source, 'rb');
        $output = null;
        try {
            $output = fopen($target, 'xb');
            self::write($output, $aad);
            do {
                $plain = fread($input, self::CHUNK);
                if ($plain === false || ($plain === '' && ! feof($input))) {
                    throw new RuntimeException('Cannot read the backup.');
                }
                $final = $plain === '';
                $tag = $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                    : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                $frame = sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, $aad, $tag);
                self::write($output, pack('N', strlen($frame)).$frame);
            } while (! $final);
            if (! fflush($output)) {
                throw new RuntimeException('Cannot flush the backup.');
            }
        } finally {
            sodium_memzero($state);
            if (is_resource($output)) {
                fclose($output);
            }
            fclose($input);
        }
    }

    /** A null destination authenticates the entire stream without writing plaintext. */
    public static function decrypt(string $source, ?string $target, #[SensitiveParameter] string $passphrase): void
    {
        $input = fopen($source, 'rb');
        $output = null;
        try {
            $prefix = self::prefix();
            if (self::read($input, strlen($prefix)) !== $prefix) {
                throw new RuntimeException('Unsupported encrypted backup header.');
            }
            $salt = self::read($input, SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $header = self::read($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $aad = $prefix.$salt.$header;
            $key = self::derive($passphrase, $salt);
            try {
                $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            } finally {
                sodium_memzero($key);
            }
            if ($target !== null) {
                $output = fopen($target, 'xb');
            }
            $overhead = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
            while (true) {
                $length = unpack('N', self::read($input, 4))[1];
                if ($length < $overhead || $length > self::CHUNK + $overhead) {
                    throw new RuntimeException('Invalid backup frame length.');
                }
                $frame = sodium_crypto_secretstream_xchacha20poly1305_pull($state, self::read($input, $length), $aad);
                if ($frame === false) {
                    throw new RuntimeException('Backup authentication failed.');
                }
                [$plain, $tag] = $frame;
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    if ($plain !== '' || fread($input, 1) !== '' || ! feof($input) || ($output && ! fflush($output))) {
                        throw new RuntimeException('Invalid end of backup.');
                    }

                    return;
                }
                if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE || $plain === '') {
                    throw new RuntimeException('Unexpected backup frame.');
                }
                if ($output) {
                    self::write($output, $plain);
                }
            }
        } finally {
            if (isset($state)) {
                sodium_memzero($state);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            fclose($input);
        }
    }

    private static function read($input, int $length): string
    {
        $bytes = stream_get_contents($input, $length);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new RuntimeException('Incomplete backup stream.');
        }

        return $bytes;
    }

    private static function write($output, #[SensitiveParameter] string $bytes): void
    {
        if (fwrite($output, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not write the backup.');
        }
    }
}
