<?php

namespace App\Console\Commands;

use App\Exceptions\BackupIntegrityException;
use App\Services\EncryptedDatabaseBackupService;
use Illuminate\Console\Command;
use Throwable;

class VerifyEncryptedBackupCommand extends Command
{
    protected $signature = 'nexatrade:verify-backup
        {path? : Path of the encrypted backup artifact on the backup disk (defaults to latest)}
        {--disk= : Override target backup storage disk (local, s3, r2)}';

    protected $description = 'Verify AES-256-GCM authentication tag, gzip decompression, and SHA-256 checksum of an encrypted database backup without modifying the live database.';

    public function handle(EncryptedDatabaseBackupService $backupService): int
    {
        $diskOption = $this->option('disk');
        $diskOverride = is_string($diskOption) && trim($diskOption) !== '' ? trim($diskOption) : null;
        $resolvedDisk = $backupService->resolveDisk($diskOverride);

        $pathArg = $this->argument('path');
        $targetPath = is_string($pathArg) && trim($pathArg) !== ''
            ? trim($pathArg)
            : $backupService->findLatestBackupPath($resolvedDisk);

        if ($targetPath === null) {
            $this->error("[BACKUP VERIFY FAILED] Tidak ada file backup (.sql.gz.enc) pada disk [{$resolvedDisk}].");

            return self::FAILURE;
        }

        try {
            $sql = $backupService->verifyAndDecryptBackup($targetPath, $resolvedDisk);
            $plaintextSha256 = hash('sha256', $sql);

            $this->info(sprintf(
                '[BACKUP VERIFIED] Disk=%s | Path=%s | DecryptedBytes=%d | PlaintextSHA256=%s',
                $resolvedDisk,
                $targetPath,
                strlen($sql),
                $plaintextSha256,
            ));

            return self::SUCCESS;
        } catch (BackupIntegrityException $e) {
            $this->error('[BACKUP INTEGRITY FAILED] '.$e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('[BACKUP VERIFY ERROR] '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
