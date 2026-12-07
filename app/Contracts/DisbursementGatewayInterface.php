<?php

namespace App\Contracts;

use App\Data\DisbursementResult;
use App\Exceptions\DisbursementException;
use App\Models\WithdrawalRequest;

interface DisbursementGatewayInterface
{
    /**
     * Dispatch an outbound bank/e-wallet payout for an approved withdrawal request.
     *
     * @throws DisbursementException
     */
    public function disburse(WithdrawalRequest $withdrawal): DisbursementResult;
}
