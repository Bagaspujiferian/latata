<?php

namespace App\Services;

use App\Models\PaymentWebhookLog;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DisbursementWebhookService
{
    public function __construct(
        private readonly EscrowLedgerService $ledgerService,
        private readonly NotificationService $notificationService,
        private readonly OpsAlertDispatcherService $opsAlertDispatcher,
    ) {}

    public function verifyIrisSignature(string $rawPayload, ?string $signatureHeader): bool
    {
        $secret = trim((string) config('nexatrade.disbursement.iris_webhook_secret', ''));
        $signature = trim((string) ($signatureHeader ?? ''));

        if ($secret === '' || $signature === '') {
            return false;
        }

        $expectedSignature = hash_hmac('sha512', $rawPayload, $secret);

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Process an inbound Midtrans Iris payout webhook with HMAC-SHA512 verification,
     * InnoDB row locking, idempotency, and atomic double-entry reversal on failure.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handleIrisWebhook(
        string $rawPayload,
        array $payload,
        ?string $signatureHeader,
    ): array {
        $referenceNo = trim((string) ($payload['reference_no'] ?? ''));

        if (! $this->verifyIrisSignature($rawPayload, $signatureHeader)) {
            $this->logWebhook(
                idempotencyKey: 'invalid_iris_sig_'.substr($referenceNo !== '' ? $referenceNo : 'unknown', 0, 50).'_'.Str::uuid(),
                signatureValid: false,
                httpStatus: 403,
                payload: $payload,
                notes: 'REJECTED_INVALID_IRIS_SIGNATURE',
            );

            return [
                'ok' => false,
                'signature_valid' => false,
                'http_status' => 403,
                'message' => 'Forbidden: Invalid or missing X-Iris-Signature.',
            ];
        }

        $rawStatus = strtolower(trim((string) ($payload['status'] ?? '')));

        if ($referenceNo === '' || $rawStatus === '') {
            return [
                'ok' => false,
                'signature_valid' => true,
                'http_status' => 422,
                'message' => 'Field reference_no dan status wajib disertakan.',
            ];
        }

        return DB::transaction(function () use ($referenceNo, $rawStatus, $payload): array {
            $withdrawal = WithdrawalRequest::where('disbursement_reference', $referenceNo)
                ->lockForUpdate()
                ->first();

            if (! $withdrawal) {
                $this->logWebhook(
                    idempotencyKey: 'iris_not_found_'.substr($referenceNo, 0, 60).'_'.Str::uuid(),
                    signatureValid: true,
                    httpStatus: 404,
                    payload: $payload,
                    notes: "WITHDRAWAL_NOT_FOUND_FOR_REF:{$referenceNo}",
                );

                return [
                    'ok' => false,
                    'signature_valid' => true,
                    'http_status' => 404,
                    'message' => "Withdrawal dengan disbursement_reference [{$referenceNo}] tidak ditemukan.",
                ];
            }

            if ($rawStatus === 'completed') {
                return $this->handleCompletedWithinLock($withdrawal, $referenceNo, $payload);
            }

            if (in_array($rawStatus, ['failed', 'rejected', 'cancelled'], true)) {
                return $this->handleFailedWithinLock($withdrawal, $referenceNo, $rawStatus, $payload);
            }

            // Intermediate states (queued / processed / approved)
            if ($withdrawal->disbursement_status === 'QUEUED') {
                $withdrawal->update([
                    'disbursement_status' => 'PROCESSING',
                ]);
            }

            $this->logWebhook(
                idempotencyKey: "iris_progress_{$referenceNo}_{$rawStatus}_".Str::uuid(),
                signatureValid: true,
                httpStatus: 200,
                payload: $payload,
                notes: "DISBURSEMENT_INTERMEDIATE_STATUS:{$rawStatus}",
            );

            return [
                'ok' => true,
                'signature_valid' => true,
                'idempotent' => false,
                'http_status' => 200,
                'disbursement_status' => $withdrawal->disbursement_status,
                'withdrawal_status' => $withdrawal->status,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleCompletedWithinLock(
        WithdrawalRequest $withdrawal,
        string $referenceNo,
        array $payload,
    ): array {
        if ($withdrawal->disbursement_status === 'COMPLETED' && $withdrawal->status === 'APPROVED_PAID') {
            $this->logWebhook(
                idempotencyKey: "iris_dup_completed_{$referenceNo}_".Str::uuid(),
                signatureValid: true,
                httpStatus: 200,
                payload: $payload,
                notes: 'IDEMPOTENT_DUPLICATE_COMPLETED',
            );

            return [
                'ok' => true,
                'signature_valid' => true,
                'idempotent' => true,
                'http_status' => 200,
                'disbursement_status' => 'COMPLETED',
                'withdrawal_status' => 'APPROVED_PAID',
            ];
        }

        if ($withdrawal->disbursement_status === 'REVERSED' || $withdrawal->status === 'REJECTED_REFUNDED') {
            $this->logWebhook(
                idempotencyKey: "iris_conflict_completed_{$referenceNo}_".Str::uuid(),
                signatureValid: true,
                httpStatus: 409,
                payload: $payload,
                notes: 'CONFLICT_COMPLETED_AFTER_REVERSAL',
            );

            return [
                'ok' => false,
                'signature_valid' => true,
                'http_status' => 409,
                'message' => 'Conflict: Penarikan ini sudah dibatalkan dan direfund sebelumnya.',
            ];
        }

        $now = now();
        $withdrawal->update([
            'status' => 'APPROVED_PAID',
            'disbursement_status' => 'COMPLETED',
            'disbursement_failure_reason' => null,
            'disbursement_settled_at' => $now,
        ]);

        $this->logWebhook(
            idempotencyKey: "iris_completed_{$referenceNo}_".Str::uuid(),
            signatureValid: true,
            httpStatus: 200,
            payload: $payload,
            notes: 'DISBURSEMENT_COMPLETED',
        );

        $userId = (int) $withdrawal->user_id;
        $wdCode = (string) $withdrawal->withdraw_code;
        $netPayout = (float) $withdrawal->net_payout;
        $bankName = (string) $withdrawal->bank_name;
        $accountNumber = (string) $withdrawal->account_number;
        $wdId = (int) $withdrawal->id;

        DB::afterCommit(function () use ($userId, $wdCode, $netPayout, $bankName, $accountNumber, $wdId, $referenceNo): void {
            $this->notificationService->notify(
                userId: $userId,
                category: 'withdrawal',
                title: "Pencairan {$wdCode} Berhasil Ditransfer",
                body: 'Dana bersih Rp '.number_format($netPayout, 0, ',', '.')." telah masuk ke {$bankName} ({$accountNumber}). Ref Iris: {$referenceNo}.",
                actionUrl: '/seller/wallet',
                refType: 'withdrawal',
                refId: $wdId,
            );
        });

        return [
            'ok' => true,
            'signature_valid' => true,
            'idempotent' => false,
            'http_status' => 200,
            'disbursement_status' => 'COMPLETED',
            'withdrawal_status' => 'APPROVED_PAID',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function handleFailedWithinLock(
        WithdrawalRequest $withdrawal,
        string $referenceNo,
        string $rawStatus,
        array $payload,
    ): array {
        if ($withdrawal->disbursement_status === 'REVERSED' || $withdrawal->status === 'REJECTED_REFUNDED') {
            $this->logWebhook(
                idempotencyKey: "iris_dup_reversed_{$referenceNo}_".Str::uuid(),
                signatureValid: true,
                httpStatus: 200,
                payload: $payload,
                notes: 'IDEMPOTENT_DUPLICATE_REVERSAL',
            );

            return [
                'ok' => true,
                'signature_valid' => true,
                'idempotent' => true,
                'http_status' => 200,
                'disbursement_status' => 'REVERSED',
                'withdrawal_status' => 'REJECTED_REFUNDED',
            ];
        }

        if ($withdrawal->disbursement_status === 'COMPLETED' && $withdrawal->status === 'APPROVED_PAID') {
            $this->logWebhook(
                idempotencyKey: "iris_conflict_failed_{$referenceNo}_".Str::uuid(),
                signatureValid: true,
                httpStatus: 409,
                payload: $payload,
                notes: 'CONFLICT_FAILED_AFTER_COMPLETED',
            );

            return [
                'ok' => false,
                'signature_valid' => true,
                'http_status' => 409,
                'message' => 'Conflict: Penarikan sudah berstatus COMPLETED dan tidak dapat di-reverse otomatis.',
            ];
        }

        $failureReason = $this->extractFailureReason($payload, $rawStatus);

        $withdrawal->update([
            'status' => 'REJECTED_REFUNDED',
            'disbursement_status' => 'REVERSED',
            'disbursement_failure_reason' => $failureReason,
            'rejection_reason' => mb_substr("Disbursement gagal ({$referenceNo}): {$failureReason}", 0, 255),
        ]);

        // Atomic double-entry refund of full held withdrawal amount back to seller available_balance
        $this->ledgerService->refundReversedDisbursement(
            userId: (int) $withdrawal->user_id,
            amount: (float) $withdrawal->amount,
            withdrawCode: (string) $withdrawal->withdraw_code,
            reason: $failureReason,
        );

        $this->logWebhook(
            idempotencyKey: "iris_reversed_{$referenceNo}_".Str::uuid(),
            signatureValid: true,
            httpStatus: 200,
            payload: $payload,
            notes: 'DISBURSEMENT_REVERSED_AND_REFUNDED',
        );

        $userId = (int) $withdrawal->user_id;
        $wdCode = (string) $withdrawal->withdraw_code;
        $wdAmount = (float) $withdrawal->amount;
        $netPayout = (float) $withdrawal->net_payout;
        $bankName = (string) $withdrawal->bank_name;
        $wdId = (int) $withdrawal->id;

        DB::afterCommit(function () use (
            $userId,
            $wdCode,
            $wdAmount,
            $netPayout,
            $bankName,
            $wdId,
            $referenceNo,
            $failureReason,
        ): void {
            $this->notificationService->notify(
                userId: $userId,
                category: 'withdrawal',
                title: "Pencairan {$wdCode} Gagal & Saldo Dikembalikan",
                body: "Transfer ke {$bankName} gagal ({$failureReason}). Saldo Rp ".number_format($wdAmount, 0, ',', '.').' telah dikembalikan ke Saldo Aktif Anda.',
                actionUrl: '/seller/wallet',
                refType: 'withdrawal',
                refId: $wdId,
            );

            $this->opsAlertDispatcher->dispatch(
                severity: OpsAlertDispatcherService::SEVERITY_WARNING,
                title: "Auto-Disbursement Failed & Reversed ({$wdCode})",
                message: "Pencairan otomatis {$wdCode} (Ref: {$referenceNo}) gagal dengan alasan: {$failureReason}. Saldo Rp ".number_format($wdAmount, 0, ',', '.').' telah dikembalikan otomatis ke dompet seller.',
                dedupKey: "disbursement_reversed:{$referenceNo}",
                context: [
                    'withdraw_code' => $wdCode,
                    'disbursement_reference' => $referenceNo,
                    'seller_user_id' => $userId,
                    'bank_name' => $bankName,
                    'amount_refunded' => number_format($wdAmount, 2, '.', ''),
                    'net_payout' => number_format($netPayout, 2, '.', ''),
                    'failure_reason' => $failureReason,
                ],
            );
        });

        return [
            'ok' => true,
            'signature_valid' => true,
            'idempotent' => false,
            'http_status' => 200,
            'disbursement_status' => 'REVERSED',
            'withdrawal_status' => 'REJECTED_REFUNDED',
            'refunded_amount' => round($wdAmount, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractFailureReason(array $payload, string $rawStatus): string
    {
        foreach (['error_message', 'reason', 'message', 'error_code'] as $field) {
            if (is_string($payload[$field] ?? null) && trim($payload[$field]) !== '') {
                return mb_substr(trim($payload[$field]), 0, 255);
            }
        }

        return "Disbursement {$rawStatus} oleh Midtrans Iris";
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function logWebhook(
        string $idempotencyKey,
        bool $signatureValid,
        int $httpStatus,
        array $payload,
        string $notes,
    ): void {
        PaymentWebhookLog::create([
            'provider' => 'midtrans_iris',
            'idempotency_key' => mb_substr($idempotencyKey, 0, 160),
            'signature_valid' => $signatureValid,
            'http_status' => $httpStatus,
            'raw_payload' => $payload,
            'processing_notes' => mb_substr($notes, 0, 255),
            'created_at' => now(),
        ]);
    }
}
