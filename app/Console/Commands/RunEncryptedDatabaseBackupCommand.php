<?php

namespace App\Console\Commands;

use App\Data\BackupArtifactResult;
use App\Services\EncryptedDatabaseBackupService;
use App\Services\OpsAlertDispatcherService;
use App\Services\SchedulerHeartbeatService;
use Illuminate\Console\Command;
use Throwable;

class RunEncryptedDatabaseBackupCommand extends Command
{
    protected $signature = 'nexatrade:backup-db
        {--disk= : Override target backup storage disk (local, s3, r2)}
        {--retention-days= : Override retention days for expired backup pruning}';

    protected $description = 'Create an authenticated AES-256-GCM encrypted gzip SQL database backup, upload to configured storage disk, and prune expired artifacts.';

    public function handle(
        EncryptedDatabaseBackupService $backupService,
        SchedulerHeartbeatService $heartbeatService,
        OpsAlertDispatcherService $alertDispatcher,
    ): int {
        $diskOption = $this->option('disk');
        $diskOverride = is_string($diskOption) && trim($diskOption) !== '' ? trim($diskOption) : null;

        $retentionOption = $this->option('retention-days');
        $retentionOverride = is_numeric($retentionOption) ? max(1, (int) $retentionOption) : null;

        try {
            /** @var array{artifact: BackupArtifactResult, summary: string} $outcome */
            $outcome = $heartbeatService->track(
                commandName: 'nexatrade:backup-db',
                displayName: 'Encrypted Off-Site Database Backup (AES-256-GCM)',
                expectedIntervalMinutes: 1440,
                callback: function () use ($backupService, $diskOverride, $retentionOverride): array {
                    $artifact = $backupService->createEncryptedBackup($diskOverride, $retentionOverride);

                    $summary = sprintf(
                        '[BACKUP OK] Disk=%s | Path=%s | Size=%d B | SHA256=%s | Pruned=%d',
                        $artifact->disk,
                        $artifact->path,
                        $artifact->sizeBytes,
                        substr($artifact->plaintextSha256, 0, 12),
                        $artifact->prunedCount,
                    );

                    return [
                        'artifact' => $artifact,
                        'summary' => $summary,
                    ];
                },
            );

            $this->info($outcome['summary']);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $targetDisk = $backupService->resolveDisk($diskOverride);

            $alertDispatcher->dispatch(
                severity: OpsAlertDispatcherService::SEVERITY_CRITICAL,
                title: 'Encrypted Database Backup Failed',
                message: 'Gagal membuat/mengunggah backup database terenkripsi AES-256-GCM: '.mb_substr($e->getMessage(), 0, 240),
                dedupKey: 'database_backup_failed',
                context: [
                    'command' => 'nexatrade:backup-db',
                    'disk' => $targetDisk,
                    'error' => mb_substr($e->getMessage(), 0, 255),
                ],
            );

            $this->error('[BACKUP FAILED] '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
