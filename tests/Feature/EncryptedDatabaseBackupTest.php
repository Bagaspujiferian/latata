<?php

namespace Tests\Feature;

use App\Contracts\DatabaseDumperInterface;
use App\Enums\HeartbeatRunStatus;
use App\Enums\WorkerHealthStatus;
use App\Exceptions\BackupIntegrityException;
use App\Models\SchedulerHeartbeat;
use App\Services\EncryptedDatabaseBackupService;
use App\Services\SchedulerHeartbeatService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class EncryptedDatabaseBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
    }

    public function test_backup_command_creates_encrypted_artifact_hides_raw_sql_records_ok_heartbeat_and_verifies_plaintext(): void
    {
        Storage::fake('backup_offsite');

        config([
            'nexatrade.backup.disk' => 'backup_offsite',
            'nexatrade.backup.directory' => 'backups/database',
            'nexatrade.backup.encryption_key' => 'nexatrade-backup-master-secret-2026',
            'nexatrade.backup.retention_days' => 14,
            // Force portable PDO snapshot path to verify real MySQL table DDL + DML export works everywhere
            'nexatrade.backup.mysqldump_binary' => 'nonexistent_mysqldump_binary_for_pdo_fallback',
        ]);

        $this->artisan('nexatrade:backup-db')
            ->expectsOutputToContain('[BACKUP OK]')
            ->assertExitCode(0);

        $files = Storage::disk('backup_offsite')->files('backups/database');
        $this->assertCount(1, $files);
        $backupPath = $files[0];
        $this->assertStringEndsWith('.sql.gz.enc', $backupPath);

        // Stored encrypted artifact MUST NOT contain readable SQL keywords or PII
        $storedContent = (string) Storage::disk('backup_offsite')->get($backupPath);
        $this->assertStringNotContainsString('CREATE TABLE', $storedContent);
        $this->assertStringNotContainsString('INSERT INTO', $storedContent);
        $this->assertStringNotContainsString('bagas@nexatrade.id', $storedContent);
        $this->assertStringContainsString('"cipher":"aes-256-gcm"', $storedContent);

        // Scheduler heartbeat recorded OK
        $heartbeat = SchedulerHeartbeat::where('command_name', 'nexatrade:backup-db')->firstOrFail();
        $this->assertSame(HeartbeatRunStatus::OK, $heartbeat->last_status);
        $this->assertSame(0, $heartbeat->consecutive_failures);
        $this->assertStringContainsString('[BACKUP OK]', (string) $heartbeat->last_summary);

        // Verify via Artisan command (auto-picks latest artifact)
        $this->artisan('nexatrade:verify-backup')
            ->expectsOutputToContain('[BACKUP VERIFIED]')
            ->assertExitCode(0);

        // Verify decrypted SQL actually contains real database schema & seeded rows
        $decryptedSql = app(EncryptedDatabaseBackupService::class)->verifyAndDecryptBackup($backupPath, 'backup_offsite');
        $this->assertStringContainsString('CREATE TABLE', $decryptedSql);
        $this->assertStringContainsString('INSERT INTO `users`', $decryptedSql);
        $this->assertStringContainsString('bagas@nexatrade.id', $decryptedSql);
    }

    public function test_aes_256_gcm_tamper_detection_rejects_single_byte_modification_and_wrong_key(): void
    {
        Storage::fake('backup_offsite');

        $expectedSql = "-- NexaTrade Deterministic Backup Test\n"
            ."CREATE TABLE `demo_ledger` (`id` BIGINT PRIMARY KEY, `amount` DECIMAL(15,2));\n"
            ."INSERT INTO `demo_ledger` (`id`, `amount`) VALUES (1, 250000.00), (2, 750000.00);\n";

        $this->app->bind(DatabaseDumperInterface::class, static fn (): DatabaseDumperInterface => new class($expectedSql) implements DatabaseDumperInterface
        {
            public function __construct(private readonly string $sql) {}

            public function dump(): string
            {
                return $this->sql;
            }
        });

        config([
            'nexatrade.backup.disk' => 'backup_offsite',
            'nexatrade.backup.directory' => 'backups/database',
            'nexatrade.backup.encryption_key' => 'strict-aes-gcm-key-2026',
            'nexatrade.backup.retention_days' => 14,
        ]);

        $backupService = app(EncryptedDatabaseBackupService::class);
        $artifact = $backupService->createEncryptedBackup();

        // Untampered artifact decrypts to 100% identical plaintext SQL
        $decrypted = $backupService->verifyAndDecryptBackup($artifact->path, 'backup_offsite');
        $this->assertSame($expectedSql, $decrypted);

        $originalEnvelopeRaw = (string) Storage::disk('backup_offsite')->get($artifact->path);

        // 1. Tamper 1 single byte inside raw ciphertext -> MUST fail AES-256-GCM auth tag verification!
        /** @var array<string, mixed> $tamperedEnvelope */
        $tamperedEnvelope = json_decode($originalEnvelopeRaw, true, 512, JSON_THROW_ON_ERROR);
        $rawCipherBytes = base64_decode((string) $tamperedEnvelope['ciphertext'], true);
        $this->assertIsString($rawCipherBytes);
        $this->assertNotSame('', $rawCipherBytes);

        // Flip 1 bit in the very first byte of ciphertext
        $rawCipherBytes[0] = chr(ord($rawCipherBytes[0]) ^ 0x01);
        $tamperedEnvelope['ciphertext'] = base64_encode($rawCipherBytes);
        Storage::disk('backup_offsite')->put($artifact->path, json_encode($tamperedEnvelope, JSON_THROW_ON_ERROR));

        try {
            $backupService->verifyAndDecryptBackup($artifact->path, 'backup_offsite');
            $this->fail('Expected BackupIntegrityException when 1 byte of AES-256-GCM ciphertext is tampered.');
        } catch (BackupIntegrityException $e) {
            $this->assertStringContainsString('AES-256-GCM', $e->getMessage());
        }

        $this->artisan('nexatrade:verify-backup', ['path' => $artifact->path])
            ->expectsOutputToContain('[BACKUP INTEGRITY FAILED]')
            ->assertExitCode(1);

        // 2. Restore intact artifact, then try decrypting with a WRONG encryption key -> MUST throw BackupIntegrityException
        Storage::disk('backup_offsite')->put($artifact->path, $originalEnvelopeRaw);
        config(['nexatrade.backup.encryption_key' => 'completely-wrong-decryption-key']);

        $this->expectException(BackupIntegrityException::class);
        $backupService->verifyAndDecryptBackup($artifact->path, 'backup_offsite');
    }

    public function test_retention_pruning_deletes_only_expired_backups_and_preserves_recent_artifacts(): void
    {
        Storage::fake('backup_offsite');

        $this->app->bind(DatabaseDumperInterface::class, static fn (): DatabaseDumperInterface => new class implements DatabaseDumperInterface
        {
            public function dump(): string
            {
                return "CREATE TABLE `ping` (`id` INT); INSERT INTO `ping` VALUES (1);\n";
            }
        });

        config([
            'nexatrade.backup.disk' => 'backup_offsite',
            'nexatrade.backup.directory' => 'backups/database',
            'nexatrade.backup.encryption_key' => 'retention-test-key-2026',
            'nexatrade.backup.retention_days' => 14,
        ]);

        $disk = Storage::disk('backup_offsite');

        // Place 2 expired artifacts (> 14 days old) and 1 recent artifact (3 days old)
        $expiredByName = 'backups/database/latata-db-20250101-020000.sql.gz.enc';
        $expiredByMtime = 'backups/database/legacy-backup-expired.sql.gz.enc';
        $recentDate = now()->subDays(3)->format('Ymd-His');
        $recentArtifact = "backups/database/latata-db-{$recentDate}.sql.gz.enc";

        $disk->put($expiredByName, '{"stub":"expired_by_name"}');
        $disk->put($expiredByMtime, '{"stub":"expired_by_mtime"}');
        $disk->put($recentArtifact, '{"stub":"recent"}');

        touch($disk->path($expiredByMtime), now()->subDays(20)->getTimestamp());
        touch($disk->path($recentArtifact), now()->subDays(3)->getTimestamp());

        $this->artisan('nexatrade:backup-db')
            ->expectsOutputToContain('Pruned=2')
            ->assertExitCode(0);

        // Expired files deleted, recent + newly generated backups preserved
        $this->assertFalse($disk->exists($expiredByName));
        $this->assertFalse($disk->exists($expiredByMtime));
        $this->assertTrue($disk->exists($recentArtifact));

        $remaining = $disk->files('backups/database');
        $this->assertCount(2, $remaining);
    }

    public function test_backup_failure_records_failed_heartbeat_and_dispatches_critical_ops_alert(): void
    {
        Storage::fake('backup_offsite');
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        $this->app->bind(DatabaseDumperInterface::class, static fn (): DatabaseDumperInterface => new class implements DatabaseDumperInterface
        {
            public function dump(): string
            {
                throw new RuntimeException('Simulated MySQL connection lost during encrypted backup dump');
            }
        });

        config([
            'nexatrade.backup.disk' => 'backup_offsite',
            'nexatrade.backup.directory' => 'backups/database',
            'nexatrade.alerts.driver' => 'telegram',
            'nexatrade.alerts.telegram_bot_token' => 'test_backup_alert_bot_token',
            'nexatrade.alerts.telegram_chat_id' => '-100777888999',
        ]);

        $this->artisan('nexatrade:backup-db')
            ->expectsOutputToContain('[BACKUP FAILED]')
            ->assertExitCode(1);

        // Heartbeat marked FAILED with error message & incremented consecutive_failures
        $heartbeat = SchedulerHeartbeat::where('command_name', 'nexatrade:backup-db')->firstOrFail();
        $this->assertSame(HeartbeatRunStatus::FAILED, $heartbeat->last_status);
        $this->assertSame(1, $heartbeat->consecutive_failures);
        $this->assertStringContainsString('Simulated MySQL connection lost', (string) $heartbeat->last_error);

        // Proactive CRITICAL alert dispatched via OpsAlertDispatcherService
        Http::assertSent(function (HttpClientRequest $request): bool {
            $text = (string) ($request->data()['text'] ?? '');

            return $request->url() === 'https://api.telegram.org/bottest_backup_alert_bot_token/sendMessage'
                && str_contains($text, '[NEXATRADE OPS ALERT • CRITICAL]')
                && str_contains($text, 'Encrypted Database Backup Failed')
                && str_contains($text, 'database_backup_failed');
        });
    }

    public function test_backup_worker_heartbeat_enforces_26_hour_stale_threshold(): void
    {
        $heartbeatService = app(SchedulerHeartbeatService::class);
        $now = CarbonImmutable::now();

        $heartbeat = SchedulerHeartbeat::where('command_name', 'nexatrade:backup-db')->firstOrFail();

        // 25 hours ago -> still HEALTHY (< 26 hours)
        $heartbeat->update([
            'last_status' => HeartbeatRunStatus::OK,
            'last_finished_at' => $now->subHours(25),
        ]);
        $this->assertSame(WorkerHealthStatus::HEALTHY, $heartbeatService->evaluateHealth($heartbeat->refresh(), $now));

        // 27 hours ago -> STALE (> 26 hours)
        $heartbeat->update([
            'last_status' => HeartbeatRunStatus::OK,
            'last_finished_at' => $now->subHours(27),
        ]);
        $this->assertSame(WorkerHealthStatus::STALE, $heartbeatService->evaluateHealth($heartbeat->refresh(), $now));
    }
}
