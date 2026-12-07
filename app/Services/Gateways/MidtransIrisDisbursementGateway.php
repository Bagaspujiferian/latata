<?php

namespace App\Services\Gateways;

use App\Contracts\DisbursementGatewayInterface;
use App\Data\DisbursementResult;
use App\Exceptions\DisbursementException;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class MidtransIrisDisbursementGateway implements DisbursementGatewayInterface
{
    /** @var array<string, string> */
    private const BANK_CODE_MAP = [
        'BCA' => 'bca',
        'BANKBCA' => 'bca',
        'BRI' => 'bri',
        'BANKBRI' => 'bri',
        'BNI' => 'bni',
        'BANKBNI' => 'bni',
        'MANDIRI' => 'mandiri',
        'BANKMANDIRI' => 'mandiri',
        'CIMB' => 'cimb',
        'CIMBNIAGA' => 'cimb',
        'PERMATA' => 'permata',
        'BANKPERMATA' => 'permata',
        'DANAMON' => 'danamon',
        'BSI' => 'bsi',
        'SEABANK' => 'seabank',
        'JAGO' => 'jago',
        'BANKJAGO' => 'jago',
        'GOPAY' => 'gopay',
        'OVO' => 'ovo',
        'DANA' => 'dana',
        'SHOPEEPAY' => 'shopeepay',
        'LINKAJA' => 'linkaja',
    ];

    public function disburse(WithdrawalRequest $withdrawal): DisbursementResult
    {
        $baseUrl = rtrim(trim((string) config('nexatrade.disbursement.iris_base_url', '')), '/');
        $creatorKey = trim((string) config('nexatrade.disbursement.iris_creator_key', ''));

        if ($baseUrl === '' || $creatorKey === '') {
            Log::error('[NexaTrade][Disbursement][MidtransIris] Iris base URL or creator key is missing.', [
                'withdrawal_id' => $withdrawal->id,
                'withdraw_code' => $withdrawal->withdraw_code,
            ]);

            throw new DisbursementException(
                'Konfigurasi Midtrans Iris (base URL / creator key) belum lengkap.'
            );
        }

        $idempotencyKey = 'IRIS-WD-'.$withdrawal->withdraw_code;
        $payoutItem = [
            'beneficiary_name' => mb_substr(trim((string) $withdrawal->account_holder), 0, 100),
            'beneficiary_account' => preg_replace('/\s+/', '', trim((string) $withdrawal->account_number)) ?? (string) $withdrawal->account_number,
            'beneficiary_bank' => $this->resolveIrisBankCode($withdrawal),
            'amount' => number_format((float) $withdrawal->net_payout, 2, '.', ''),
            'notes' => mb_substr("Pencairan NexaTrade {$withdrawal->withdraw_code}", 0, 100),
        ];

        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->asJson()
                ->withBasicAuth($creatorKey, '')
                ->withHeaders([
                    'X-Idempotency-Key' => $idempotencyKey,
                ])
                ->post("{$baseUrl}/payouts", [
                    'payouts' => [$payoutItem],
                ]);
        } catch (Throwable $e) {
            Log::error('[NexaTrade][Disbursement][MidtransIris] HTTP transport error during payout creation.', [
                'withdrawal_id' => $withdrawal->id,
                'withdraw_code' => $withdrawal->withdraw_code,
                'error' => $e->getMessage(),
            ]);

            throw new DisbursementException(
                'Gagal terhubung ke Midtrans Iris API (timeout atau gangguan jaringan).'
            );
        }

        $rawBody = $response->json();
        $json = is_array($rawBody) ? $rawBody : [];

        if (! $response->successful()) {
            $errorSummary = $this->extractErrorMessage($json, "HTTP {$response->status()} dari Midtrans Iris");

            Log::error('[NexaTrade][Disbursement][MidtransIris] Non-2xx response from Iris /payouts.', [
                'withdrawal_id' => $withdrawal->id,
                'withdraw_code' => $withdrawal->withdraw_code,
                'http_status' => $response->status(),
                'error_summary' => $errorSummary,
            ]);

            throw new DisbursementException("Midtrans Iris menolak permintaan pencairan: {$errorSummary}");
        }

        $firstPayout = is_array($json['payouts'][0] ?? null) ? $json['payouts'][0] : $json;
        $referenceNo = trim((string) ($firstPayout['reference_no'] ?? ''));

        if ($referenceNo === '') {
            Log::error('[NexaTrade][Disbursement][MidtransIris] Missing reference_no in Iris response.', [
                'withdrawal_id' => $withdrawal->id,
                'withdraw_code' => $withdrawal->withdraw_code,
            ]);

            throw new DisbursementException('Midtrans Iris tidak mengembalikan reference_no yang valid.');
        }

        $irisStatus = strtolower(trim((string) ($firstPayout['status'] ?? 'queued')));
        $mappedStatus = match ($irisStatus) {
            'completed' => 'COMPLETED',
            'failed', 'rejected' => 'FAILED',
            default => 'PROCESSING',
        };

        $failureReason = $mappedStatus === 'FAILED'
            ? $this->extractErrorMessage($firstPayout, 'Payout gagal diproses oleh Midtrans Iris')
            : null;

        return new DisbursementResult(
            driver: 'midtrans_iris',
            referenceNo: $referenceNo,
            status: $mappedStatus,
            failureReason: $failureReason,
            rawResponse: $json,
        );
    }

    private function resolveIrisBankCode(WithdrawalRequest $withdrawal): string
    {
        $candidate = $withdrawal->relationLoaded('bankAccount') && $withdrawal->bankAccount !== null
            ? (string) $withdrawal->bankAccount->bank_code
            : (string) $withdrawal->bank_name;

        $normalizedKey = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $candidate) ?? '');

        if (isset(self::BANK_CODE_MAP[$normalizedKey])) {
            return self::BANK_CODE_MAP[$normalizedKey];
        }

        $fallback = strtolower($normalizedKey);

        return $fallback !== '' ? mb_substr($fallback, 0, 20) : 'bca';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractErrorMessage(array $payload, string $default): string
    {
        if (is_string($payload['error_message'] ?? null) && trim($payload['error_message']) !== '') {
            return mb_substr(trim($payload['error_message']), 0, 200);
        }

        if (is_array($payload['errors'] ?? null) && $payload['errors'] !== []) {
            $first = reset($payload['errors']);
            if (is_string($first) && trim($first) !== '') {
                return mb_substr(trim($first), 0, 200);
            }
            if (is_array($first) && is_string($first[0] ?? null)) {
                return mb_substr(trim($first[0]), 0, 200);
            }
        }

        if (is_string($payload['message'] ?? null) && trim($payload['message']) !== '') {
            return mb_substr(trim($payload['message']), 0, 200);
        }

        return $default;
    }
}
