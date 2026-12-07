<?php

namespace App\Services;

use App\Contracts\DatabaseDumperInterface;
use App\Data\BackupArtifactResult;
use App\Exceptions\BackupIntegrityException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;

class EncryptedDatabaseBackupService
{
    private const ENVELOPE_FORMAT = 'nexatrade-db-backup';

    private const ENVELOPE_VERSION = 1;

    private const CIPHER = 'aes-256-gcm';

    private const IV_LENGTH = 12;

    private const TAG_LENGTH = 16;

    public function __construct(
        private readonly DatabaseDumperInterface $dumper,
    ) {}

    /**
     * Dump database, gzip-compress, encrypt with authenticated AES-256-GCM, store off-site, and prune expired backups.
     */
    public function createEncryptedBackup(
        ?string $diskOverride = null,
        ?int $retentionDaysOverride = null,
    ): BackupArtifactResult {
        $disk = $this->resolveDisk($diskOverride);
        $directory = $this->resolveDirectory();
        $retentionDays = max(1, (int) ($retentionDaysOverride ?? config('nexatrade.backup.retention_days', 14)));

        $sql = $this->dumper->dump();
        if (trim($sql) === '') {
            throw new BackupIntegrityException('Database dump menghasilkan output SQL kosong.');
        }

        $plaintextSha256 = hash('sha256', $sql);
        $compressed = gzencode($sql, 9);
        if ($compressed === false) {
            throw new BackupIntegrityException('Gagal mengompresi payload SQL backup menggunakan gzip.');
        }

        $key = $this->deriveEncryptionKey();
        $iv = random_bytes(self::IV_LENGTH);
        $aad = $this->buildAuthenticatedAdditionalData($plaintextSha256);
        $tag = '';

        $ciphertextRaw = openssl_encrypt(
            $compressed,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            self::TAG_LENGTH,
        );

        if ($ciphertextRaw === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new BackupIntegrityException('Gagal mengenkripsi payload backup menggunakan AES-256-GCM.');
        }

        $createdAt = CarbonImmutable::now();

        $envelope = [
            'format' => self::ENVELOPE_FORMAT,
            'version' => self::ENVELOPE_VERSION,
            'cipher' => self::CIPHER,
            'compression' => 'gzip',
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'plaintext_sha256' => $plaintextSha256,
            'created_at' => $createdAt->toIso8601String(),
            'ciphertext' => base64_encode($ciphertextRaw),
        ];

        try {
            $envelopeJson = json_encode($envelope, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new BackupIntegrityException('Gagal menyusun amplop JSON backup terenkripsi: '.$e->getMessage(), 0, $e);
        }

        $ciphertextSha256 = hash('sha256', $envelopeJson);
        $storage = Storage::disk($disk);

        $baseName = 'latata-db-'.$createdAt->format('Ymd-His');
        $path = ($directory !== '' ? "{$directory}/" : '')."{$baseName}.sql.gz.enc";

        if ($storage->exists($path)) {
            $path = ($directory !== '' ? "{$directory}/" : '')."{$baseName}-".strtolower(Str::random(4)).'.sql.gz.enc';
        }

        $stored = $storage->put($path, $envelopeJson);
        if ($stored === false) {
            throw new BackupIntegrityException("Gagal menyimpan artefak backup terenkripsi ke disk [{$disk}] pada path [{$path}].");
        }

        $prunedCount = $this->pruneExpiredBackups(
            diskOverride: $disk,
            retentionDaysOverride: $retentionDays,
            excludePath: $path,
        );

        return new BackupArtifactResult(
            path: $path,
            disk: $disk,
            sizeBytes: strlen($envelopeJson),
            plaintextSha256: $plaintextSha256,
            ciphertextSha256: $ciphertextSha256,
            prunedCount: $prunedCount,
            createdAt: $createdAt,
        );
    }

    /**
     * Delete encrypted backup artifacts older than configured retention_days.
     */
    public function pruneExpiredBackups(
        ?string $diskOverride = null,
        ?int $retentionDaysOverride = null,
        ?string $excludePath = null,
    ): int {
        $disk = $this->resolveDisk($diskOverride);
        $directory = $this->resolveDirectory();
        $retentionDays = max(1, (int) ($retentionDaysOverride ?? config('nexatrade.backup.retention_days', 14)));

        $storage = Storage::disk($disk);
        $files = $storage->files($directory);
        $cutoffTimestamp = CarbonImmutable::now()->subDays($retentionDays)->getTimestamp();

        $pruned = 0;

        foreach ($files as $file) {
            if (! str_ends_with($file, '.sql.gz.enc')) {
                continue;
            }

            if ($excludePath !== null && $file === $excludePath) {
                continue;
            }

            $fileTimestamp = $this->resolveBackupFileTimestamp($storage, $file);
            if ($fileTimestamp < $cutoffTimestamp) {
                if ($storage->delete($file)) {
                    $pruned++;
                }
            }
        }

        return $pruned;
    }

    /**
     * Verify AES-256-GCM authenticity, decompress gzip payload, verify plaintext SHA-256, and return decrypted SQL.
     *
     * @throws BackupIntegrityException
     */
    public function verifyAndDecryptBackup(string $path, ?string $diskOverride = null): string
    {
        $disk = $this->resolveDisk($diskOverride);
        $storage = Storage::disk($disk);

        if (! $storage->exists($path)) {
            throw new BackupIntegrityException("Artefak backup [{$path}] tidak ditemukan pada disk [{$disk}].");
        }

        $rawContent = $storage->get($path);
        if (! is_string($rawContent) || trim($rawContent) === '') {
            throw new BackupIntegrityException("Isi artefak backup [{$path}] kosong atau tidak dapat dibaca.");
        }

        try {
            $envelope = json_decode($rawContent, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new BackupIntegrityException('Format amplop backup rusak (JSON tidak valid): '.$e->getMessage(), 0, $e);
        }

        if (! is_array($envelope)) {
            throw new BackupIntegrityException('Struktur amplop backup tidak valid.');
        }

        $format = $envelope['format'] ?? null;
        $version = $envelope['version'] ?? null;
        $cipher = $envelope['cipher'] ?? null;
        $ivB64 = $envelope['iv'] ?? null;
        $tagB64 = $envelope['tag'] ?? null;
        $ciphertextB64 = $envelope['ciphertext'] ?? null;
        $expectedPlaintextSha256 = $envelope['plaintext_sha256'] ?? null;

        if (
            $format !== self::ENVELOPE_FORMAT
            || $version !== self::ENVELOPE_VERSION
            || $cipher !== self::CIPHER
            || ! is_string($ivB64)
            || ! is_string($tagB64)
            || ! is_string($ciphertextB64)
            || ! is_string($expectedPlaintextSha256)
            || ! preg_match('/^[a-f0-9]{64}$/i', $expectedPlaintextSha256)
        ) {
            throw new BackupIntegrityException('Metadata amplop backup terenkripsi tidak valid atau tidak dikenali.');
        }

        $iv = base64_decode($ivB64, true);
        $tag = base64_decode($tagB64, true);
        $ciphertext = base64_decode($ciphertextB64, true);

        if (
            $iv === false
            || strlen($iv) !== self::IV_LENGTH
            || $tag === false
            || strlen($tag) !== self::TAG_LENGTH
            || $ciphertext === false
            || $ciphertext === ''
        ) {
            throw new BackupIntegrityException('Komponen kriptografi (IV / auth tag / ciphertext) korup atau termodifikasi.');
        }

        $key = $this->deriveEncryptionKey();
        $aad = $this->buildAuthenticatedAdditionalData($expectedPlaintextSha256);

        $decryptedCompressed = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
        );

        if ($decryptedCompressed === false) {
            throw new BackupIntegrityException(
                'Verifikasi autentikasi AES-256-GCM gagal: ciphertext/tag telah dimodifikasi (tampered) atau kunci enkripsi salah.'
            );
        }

        $sql = @gzdecode($decryptedCompressed);
        if ($sql === false) {
            throw new BackupIntegrityException('Dekompresi payload gzip backup gagal (data korup).');
        }

        $actualPlaintextSha256 = hash('sha256', $sql);
        if (! hash_equals(strtolower($expectedPlaintextSha256), strtolower($actualPlaintextSha256))) {
            throw new BackupIntegrityException('Verifikasi integritas SHA-256 plaintext SQL gagal: digest tidak cocok.');
        }

        return $sql;
    }

    /**
     * Find the most recent encrypted backup artifact path on the configured disk.
     */
    public function findLatestBackupPath(?string $diskOverride = null): ?string
    {
        $disk = $this->resolveDisk($diskOverride);
        $directory = $this->resolveDirectory();
        $storage = Storage::disk($disk);

        $files = array_values(array_filter(
            $storage->files($directory),
            static fn (string $file): bool => str_ends_with($file, '.sql.gz.enc'),
        ));

        if ($files === []) {
            return null;
        }

        usort($files, function (string $a, string $b) use ($storage): int {
            $tsA = $this->resolveBackupFileTimestamp($storage, $a);
            $tsB = $this->resolveBackupFileTimestamp($storage, $b);

            if ($tsA !== $tsB) {
                return $tsB <=> $tsA;
            }

            return strcmp($b, $a);
        });

        return $files[0];
    }

    public function resolveDisk(?string $diskOverride = null): string
    {
        $disk = trim((string) ($diskOverride ?? config('nexatrade.backup.disk', 'local')));

        return $disk !== '' ? $disk : 'local';
    }

    public function resolveDirectory(): string
    {
        return trim((string) config('nexatrade.backup.directory', 'backups/database'), '/');
    }

    private function deriveEncryptionKey(): string
    {
        $configuredKey = trim((string) config('nexatrade.backup.encryption_key', ''));
        $rawMaterial = $configuredKey !== ''
            ? $configuredKey
            : trim((string) config('app.key', ''));

        if ($rawMaterial === '') {
            throw new BackupIntegrityException(
                'Kunci enkripsi backup (NEXATRADE_BACKUP_ENCRYPTION_KEY / APP_KEY) belum dikonfigurasi.'
            );
        }

        return hash('sha256', $rawMaterial, true);
    }

    private function buildAuthenticatedAdditionalData(string $plaintextSha256): string
    {
        return self::ENVELOPE_FORMAT.':v'.self::ENVELOPE_VERSION.':'.strtolower($plaintextSha256);
    }

    private function resolveBackupFileTimestamp(Filesystem $storage, string $file): int
    {
        $lastModified = $storage->lastModified($file);
        $basename = basename($file);

        if (preg_match('/latata-db-(\d{8})-(\d{6})/', $basename, $matches) === 1) {
            $parsed = CarbonImmutable::createFromFormat('Ymd-His', $matches[1].'-'.$matches[2]);
            if ($parsed instanceof CarbonImmutable) {
                return min($lastModified, $parsed->getTimestamp());
            }
        }

        return $lastModified;
    }
}
