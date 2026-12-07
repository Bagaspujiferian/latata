<?php

namespace App\Services\Gateways;

use App\Contracts\DisbursementGatewayInterface;
use App\Data\DisbursementResult;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Facades\Log;

class MockDisbursementGateway implements DisbursementGatewayInterface
{
    public function disburse(WithdrawalRequest $withdrawal): DisbursementResult
    {
        $referenceNo = 'MOCK-IRIS-'.$withdrawal->withdraw_code;

        Log::info('[NexaTrade][Disbursement][MockDriver] Instant mock payout simulated.', [
            'driver' => 'mock',
            'withdrawal_id' => $withdrawal->id,
            'withdraw_code' => $withdrawal->withdraw_code,
            'reference_no' => $referenceNo,
            'bank_name' => $withdrawal->bank_name,
            'net_payout' => (string) $withdrawal->net_payout,
        ]);

        return new DisbursementResult(
            driver: 'mock',
            referenceNo: $referenceNo,
            status: 'COMPLETED',
            failureReason: null,
            rawResponse: [
                'mock' => true,
                'reference_no' => $referenceNo,
                'status' => 'completed',
                'amount' => number_format((float) $withdrawal->net_payout, 2, '.', ''),
            ],
        );
    }
}
