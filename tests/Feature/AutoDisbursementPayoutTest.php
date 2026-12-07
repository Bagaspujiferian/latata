<?php

namespace Tests\Feature;

use App\Enums\AdminSubrole;
use App\Jobs\DispatchWithdrawalDisbursementJob;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletMutation;
use App\Services\FinanceAndLedgerAuditService;
use App\Services\NotificationService;
use App\Services\OrderStateAndSlaService;
use App\Services\WithdrawalApprovalService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AutoDisbursementPayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_maker_checker_final_approval_dispatches_iris_job_sends_idempotent_payout_and_prevents_double_transfer(): void
    {
        config([
            'nexatrade.disbursement.driver' => 'midtrans_iris',
            'nexatrade.disbursement.iris_base_url' => 'https://app.sandbox.midtrans.com/iris/api/v1',
            'nexatrade.disbursement.iris_creator_key' => 'IRIS-creator-test-key-2026',
            'nexatrade.withdrawal_maker_checker_threshold' => 100000.00,
        ]);

        Queue::fake();
        Http::fake([
            'https://app.sandbox.midtrans.com/iris/api/v1/payouts' => Http::response([
                'payouts' => [
                    [
                        'status' => 'queued',
                        'reference_no' => 'IRIS-REF-2026-0001',
                    ],
                ],
            ], 201),
        ]);

        $seller = User::where('email', 'juragan@nexatrade.id')->firstOrFail();
        $superAdmin = User::where('email', 'admin@nexatrade.id')->firstOrFail();
        $financeMaker = User::create([
            'name' => 'Finance Iris Maker',
            'email' => 'finance.iris.maker@nexatrade.id',
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'admin_subrole' => AdminSubrole::FINANCE,
            'is_active' => true,
        ]);
        Wallet::create(['user_id' => $financeMaker->id]);

        $withdrawal = app(OrderStateAndSlaService::class)->requestWithdrawal(
            userId: $seller->id,
            bankName: 'BCA',
            accountNumber: '8830192841',
            accountHolder: 'RAKA PRATAMA',
            amount: 150000.00,
        );

        $approvalService = app(WithdrawalApprovalService::class);

        // Stage 1 (Maker): transitions to MAKER_APPROVED, MUST NOT queue disbursement yet
        $afterMaker = $approvalService->approve($withdrawal->id, $financeMaker->id);
        $this->assertSame('MAKER_APPROVED', $afterMaker->status);
        $this->assertNull($afterMaker->disbursement_status);
        Queue::assertNotPushed(DispatchWithdrawalDisbursementJob::class);

        // Stage 2 (Checker): final approval queues DispatchWithdrawalDisbursementJob afterCommit
        $afterChecker = $approvalService->approve($withdrawal->id, $superAdmin->id);
        $this->assertSame('APPROVED', $afterChecker->status);
        $this->assertSame('midtrans_iris', $afterChecker->disbursement_driver);
        $this->assertSame('QUEUED', $afterChecker->disbursement_status);

        Queue::assertPushed(DispatchWithdrawalDisbursementJob::class, function (DispatchWithdrawalDisbursementJob $job) use ($withdrawal): bool {
            return $job->withdrawalId === (int) $withdrawal->id && $job->afterCommit === true;
        });

        // Run the queued job once -> dispatches to Midtrans Iris /payouts
        $job = new DispatchWithdrawalDisbursementJob((int) $withdrawal->id);
        $job->handle(app(NotificationService::class));

        $expectedIdempotencyKey = 'IRIS-WD-'.$withdrawal->withdraw_code;
        Http::assertSentCount(1);
        Http::assertSent(function (HttpClientRequest $request) use ($withdrawal, $expectedIdempotencyKey): bool {
            $payouts = $request->data()['payouts'] ?? [];
            $item = $payouts[0] ?? [];

            return $request->url() === 'https://app.sandbox.midtrans.com/iris/api/v1/payouts'
                && $request->hasHeader('X-Idempotency-Key', $expectedIdempotencyKey)
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('IRIS-creator-test-key-2026:'))
                && ($item['beneficiary_name'] ?? null) === 'RAKA PRATAMA'
                && ($item['beneficiary_account'] ?? null) === '8830192841'
                && ($item['beneficiary_bank'] ?? null) === 'bca'
                && ($item['amount'] ?? null) === '147500.00'
                && str_contains((string) ($item['notes'] ?? ''), $withdrawal->withdraw_code);
        });

        $withdrawal->refresh();
        $this->assertSame('IRIS-REF-2026-0001', $withdrawal->disbursement_reference);
        $this->assertSame('PROCESSING', $withdrawal->disbursement_status);
        $this->assertNotNull($withdrawal->disbursement_dispatched_at);

        // Execute the exact same job a SECOND time -> MUST be strictly idempotent (0 duplicate Iris API calls!)
        $duplicateJob = new DispatchWithdrawalDisbursementJob((int) $withdrawal->id);
        $duplicateJob->handle(app(NotificationService::class));

        Http::assertSentCount(1);
    }

    public function test_iris_completed_webhook_settles_withdrawal_and_is_idempotent_on_duplicate_delivery(): void
    {
        $webhookSecret = 'iris-webhook-secret-prod-test-2026';
        config([
            'nexatrade.disbursement.driver' => 'midtrans_iris',
            'nexatrade.disbursement.iris_webhook_secret' => $webhookSecret,
        ]);

        $seller = User::where('email', 'juragan@nexatrade.id')->firstOrFail();

        $withdrawal = app(OrderStateAndSlaService::class)->requestWithdrawal(
            userId: $seller->id,
            bankName: 'BCA',
            accountNumber: '8830192841',
            accountHolder: 'RAKA PRATAMA',
            amount: 100000.00,
        );

        $withdrawal->update([
            'status' => 'APPROVED',
            'disbursement_driver' => 'midtrans_iris',
            'disbursement_reference' => 'IRIS-REF-COMPLETE-01',
            'disbursement_status' => 'PROCESSING',
            'disbursement_dispatched_at' => now(),
        ]);

        $payload = [
            'reference_no' => 'IRIS-REF-COMPLETE-01',
            'amount' => '97500.00',
            'status' => 'completed',
            'updated_at' => now()->toIso8601String(),
        ];
        $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha512', $rawBody, $webhookSecret);

        // 1st delivery: settles withdrawal to APPROVED_PAID + COMPLETED
        $firstResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/disbursement/iris',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_IRIS_SIGNATURE' => $signature,
            ],
            content: $rawBody,
        );

        $firstResponse->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('disbursement_status', 'COMPLETED')
            ->assertJsonPath('withdrawal_status', 'APPROVED_PAID');

        $withdrawal->refresh();
        $this->assertSame('APPROVED_PAID', $withdrawal->status);
        $this->assertSame('COMPLETED', $withdrawal->disbursement_status);
        $this->assertNotNull($withdrawal->disbursement_settled_at);
        $firstSettledAt = $withdrawal->disbursement_settled_at->toIso8601String();

        // 2nd delivery (duplicate replay): strictly idempotent
        $this->travel(5)->seconds();
        $secondResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/disbursement/iris',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_IRIS_SIGNATURE' => $signature,
            ],
            content: $rawBody,
        );

        $secondResponse->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('idempotent', true)
            ->assertJsonPath('disbursement_status', 'COMPLETED');

        $withdrawal->refresh();
        $this->assertSame($firstSettledAt, $withdrawal->disbursement_settled_at?->toIso8601String());

        $audit = app(FinanceAndLedgerAuditService::class)->runGlobalLedgerAudit('iris_completed_webhook_test');
        $this->assertSame('BALANCED', $audit->status);
        $this->assertSame('0.00', (string) $audit->discrepancy_amount);
    }

    public function test_iris_failed_webhook_reverses_withdrawal_refunds_seller_atomically_triggers_warning_alert_is_idempotent_and_keeps_ledger_balanced(): void
    {
        $webhookSecret = 'iris-reversal-secret-2026';
        config([
            'nexatrade.disbursement.driver' => 'midtrans_iris',
            'nexatrade.disbursement.iris_base_url' => 'https://app.sandbox.midtrans.com/iris/api/v1',
            'nexatrade.disbursement.iris_creator_key' => 'IRIS-creator-reversal-key',
            'nexatrade.disbursement.iris_webhook_secret' => $webhookSecret,
            'nexatrade.alerts.driver' => 'discord',
            'nexatrade.alerts.discord_webhook_url' => 'https://discord.com/api/webhooks/test-ops-alert',
        ]);

        Http::fake([
            'https://app.sandbox.midtrans.com/iris/api/v1/payouts' => Http::response([
                'payouts' => [
                    [
                        'status' => 'queued',
                        'reference_no' => 'IRIS-REF-FAIL-99',
                    ],
                ],
            ], 201),
            'https://discord.com/api/webhooks/test-ops-alert' => Http::response(['ok' => true], 204),
        ]);

        Queue::fake();

        $seller = User::where('email', 'juragan@nexatrade.id')->firstOrFail();
        $superAdmin = User::where('email', 'admin@nexatrade.id')->firstOrFail();

        $balanceBeforeWithdrawal = (float) $seller->wallet->refresh()->available_balance;

        // Seller requests Rp 150.000 withdrawal -> upfront WITHDRAW_HOLD debits available_balance
        $withdrawal = app(OrderStateAndSlaService::class)->requestWithdrawal(
            userId: $seller->id,
            bankName: 'BCA',
            accountNumber: '8830192841',
            accountHolder: 'RAKA PRATAMA',
            amount: 150000.00,
        );

        $this->assertEqualsWithDelta(
            $balanceBeforeWithdrawal - 150000.00,
            (float) $seller->wallet->refresh()->available_balance,
            0.01,
        );

        // Single-stage approval (< Rp 5.000.000) -> queues job -> execute job
        app(WithdrawalApprovalService::class)->approve($withdrawal->id, $superAdmin->id);
        (new DispatchWithdrawalDisbursementJob((int) $withdrawal->id))->handle(app(NotificationService::class));

        $withdrawal->refresh();
        $this->assertSame('IRIS-REF-FAIL-99', $withdrawal->disbursement_reference);
        $this->assertSame('PROCESSING', $withdrawal->disbursement_status);

        // Midtrans Iris sends FAILED webhook with valid HMAC-SHA512 signature
        $failedPayload = [
            'reference_no' => 'IRIS-REF-FAIL-99',
            'amount' => '147500.00',
            'status' => 'failed',
            'error_code' => '001',
            'error_message' => 'Beneficiary account is closed or invalid',
        ];
        $rawBody = json_encode($failedPayload, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha512', $rawBody, $webhookSecret);

        $firstFailedResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/disbursement/iris',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_IRIS_SIGNATURE' => $signature,
            ],
            content: $rawBody,
        );

        $firstFailedResponse->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('disbursement_status', 'REVERSED')
            ->assertJsonPath('withdrawal_status', 'REJECTED_REFUNDED');

        $withdrawal->refresh();
        $this->assertSame('REJECTED_REFUNDED', $withdrawal->status);
        $this->assertSame('REVERSED', $withdrawal->disbursement_status);
        $this->assertSame('Beneficiary account is closed or invalid', $withdrawal->disbursement_failure_reason);

        // Seller's full Rp 150.000 balance is restored atomically via double-entry ledger
        $this->assertEqualsWithDelta(
            $balanceBeforeWithdrawal,
            (float) $seller->wallet->refresh()->available_balance,
            0.01,
        );

        $reversalMutationCount = WalletMutation::where('reference_code', 'WD-REV-'.$withdrawal->withdraw_code)
            ->where('mutation_type', 'WITHDRAW_DISBURSEMENT_REVERSAL')
            ->count();
        $this->assertSame(1, $reversalMutationCount);

        // OpsAlertDispatcherService dispatched WARNING alert to Discord
        Http::assertSent(function (HttpClientRequest $request) use ($withdrawal): bool {
            return $request->url() === 'https://discord.com/api/webhooks/test-ops-alert'
                && str_contains((string) ($request->data()['content'] ?? ''), '[WARNING]')
                && str_contains((string) ($request->data()['content'] ?? ''), $withdrawal->withdraw_code);
        });

        // Replay the exact same FAILED webhook a 2nd time -> MUST BE 100% IDEMPOTENT (0 double-refund!)
        $secondFailedResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/disbursement/iris',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_IRIS_SIGNATURE' => $signature,
            ],
            content: $rawBody,
        );

        $secondFailedResponse->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('idempotent', true)
            ->assertJsonPath('disbursement_status', 'REVERSED');

        // Wallet balance unchanged and reversal ledger row count stays strictly 1
        $this->assertEqualsWithDelta(
            $balanceBeforeWithdrawal,
            (float) $seller->wallet->refresh()->available_balance,
            0.01,
        );
        $this->assertSame(
            1,
            WalletMutation::where('reference_code', 'WD-REV-'.$withdrawal->withdraw_code)->count()
        );

        // Global Ledger Audit MUST remain 100% BALANCED with Discrepancy = Rp 0,00
        $audit = app(FinanceAndLedgerAuditService::class)->runGlobalLedgerAudit('iris_failed_reversal_test');
        $this->assertSame('BALANCED', $audit->status);
        $this->assertSame('0.00', (string) $audit->discrepancy_amount);
    }

    public function test_iris_webhook_rejects_forged_or_missing_signature_and_empty_secret_without_mutating_state(): void
    {
        config([
            'nexatrade.disbursement.driver' => 'midtrans_iris',
            'nexatrade.disbursement.iris_webhook_secret' => 'super-secret-iris-key',
        ]);

        $seller = User::where('email', 'juragan@nexatrade.id')->firstOrFail();
        $withdrawal = app(OrderStateAndSlaService::class)->requestWithdrawal(
            userId: $seller->id,
            bankName: 'BCA',
            accountNumber: '8830192841',
            accountHolder: 'RAKA PRATAMA',
            amount: 100000.00,
        );
        $withdrawal->update([
            'status' => 'APPROVED',
            'disbursement_driver' => 'midtrans_iris',
            'disbursement_reference' => 'IRIS-REF-FORGED-01',
            'disbursement_status' => 'PROCESSING',
        ]);

        $balanceAfterHold = (float) $seller->wallet->refresh()->available_balance;
        $rawBody = json_encode([
            'reference_no' => 'IRIS-REF-FORGED-01',
            'status' => 'failed',
            'error_message' => 'Forged attacker reversal attempt',
        ], JSON_THROW_ON_ERROR);

        // 1. Forged signature -> HTTP 403
        $forgedResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/disbursement/iris',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_IRIS_SIGNATURE' => str_repeat('a', 128),
            ],
            content: $rawBody,
        );
        $forgedResponse->assertForbidden()->assertJsonPath('signature_valid', false);

        // 2. Missing signature -> HTTP 403
        $missingSigResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/disbursement/iris',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            content: $rawBody,
        );
        $missingSigResponse->assertForbidden()->assertJsonPath('signature_valid', false);

        // 3. Empty webhook secret configured -> HTTP 403 even if signed with empty string
        config(['nexatrade.disbursement.iris_webhook_secret' => '']);
        $emptySecretSig = hash_hmac('sha512', $rawBody, '');
        $emptySecretResponse = $this->call(
            method: 'POST',
            uri: '/webhooks/disbursement/iris',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_IRIS_SIGNATURE' => $emptySecretSig,
            ],
            content: $rawBody,
        );
        $emptySecretResponse->assertForbidden()->assertJsonPath('signature_valid', false);

        // State completely untouched
        $withdrawal->refresh();
        $this->assertSame('APPROVED', $withdrawal->status);
        $this->assertSame('PROCESSING', $withdrawal->disbursement_status);
        $this->assertEqualsWithDelta($balanceAfterHold, (float) $seller->wallet->refresh()->available_balance, 0.01);
        $this->assertSame(0, WalletMutation::where('reference_code', 'WD-REV-'.$withdrawal->withdraw_code)->count());
    }

    public function test_mock_disbursement_driver_settles_instantly_without_network_calls(): void
    {
        config([
            'nexatrade.disbursement.driver' => 'mock',
        ]);

        Http::fake();
        Queue::fake();

        $seller = User::where('email', 'juragan@nexatrade.id')->firstOrFail();
        $superAdmin = User::where('email', 'admin@nexatrade.id')->firstOrFail();

        $withdrawal = app(OrderStateAndSlaService::class)->requestWithdrawal(
            userId: $seller->id,
            bankName: 'BCA',
            accountNumber: '8830192841',
            accountHolder: 'RAKA PRATAMA',
            amount: 50000.00,
        );

        $approved = app(WithdrawalApprovalService::class)->approve($withdrawal->id, $superAdmin->id);
        $this->assertSame('APPROVED', $approved->status);
        $this->assertSame('mock', $approved->disbursement_driver);
        $this->assertSame('QUEUED', $approved->disbursement_status);

        (new DispatchWithdrawalDisbursementJob((int) $withdrawal->id))->handle(app(NotificationService::class));

        Http::assertNothingSent();

        $withdrawal->refresh();
        $this->assertSame('APPROVED_PAID', $withdrawal->status);
        $this->assertSame('COMPLETED', $withdrawal->disbursement_status);
        $this->assertSame('MOCK-IRIS-'.$withdrawal->withdraw_code, $withdrawal->disbursement_reference);
        $this->assertNotNull($withdrawal->disbursement_dispatched_at);
        $this->assertNotNull($withdrawal->disbursement_settled_at);
    }
}
