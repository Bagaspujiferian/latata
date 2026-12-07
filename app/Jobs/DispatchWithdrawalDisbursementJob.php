<?php

namespace App\Jobs;

use App\Contracts\DisbursementGatewayInterface;
use App\Models\WithdrawalRequest;
use App\Services\NotificationService;
use App\Services\OpsAlertDispatcherService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class DispatchWithdrawalDisbursementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60, 180];

    public function __construct(
        public int $withdrawalId,
    ) {
        $this->afterCommit();
    }

    /**
     * Idempotently claim and dispatch an approved withdrawal to the configured disbursement gateway.
     */
    public function handle(NotificationService $notificationService): void
    {
        $driver = strtolower(trim((string) config('nexatrade.disbursement.driver', 'manual')));
        if ($driver === 'manual') {
            return;
        }

        // Phase 1: Atomically lock and claim the withdrawal row so concurrent/duplicate workers never double-disburse.
        /** @var WithdrawalRequest|null $claimedWithdrawal */
        $claimedWithdrawal = DB::transaction(function () use ($driver): ?WithdrawalRequest {
            $withdrawal = WithdrawalRequest::with('bankAccount')
                ->where('id', $this->withdrawalId)
                ->lockForUpdate()
                ->first();

            if (! $withdrawal) {
                return null;
            }

            if (! in_array($withdrawal->status, ['APPROVED', 'APPROVED_PAID'], true)) {
                return null;
            }

            if ($withdrawal->disbursement_reference !== null) {
                return null;
            }

            if (in_array($withdrawal->disbursement_status, ['PROCESSING', 'COMPLETED', 'REVERSED'], true)) {
                return null;
            }

            $withdrawal->update([
                'disbursement_driver' => $driver,
                'disbursement_status' => 'PROCESSING',
                'disbursement_failure_reason' => null,
            ]);

            return $withdrawal;
        });

        if (! $claimedWithdrawal) {
            return;
        }

        // Phase 2: Invoke external disbursement gateway outside the InnoDB row lock.
        try {
            $result = app(DisbursementGatewayInterface::class)->disburse($claimedWithdrawal);
        } catch (Throwable $e) {
            DB::transaction(function () use ($e): void {
                $locked = WithdrawalRequest::where('id', $this->withdrawalId)
                    ->lockForUpdate()
                    ->first();

                if ($locked && $locked->disbursement_reference === null && $locked->disbursement_status === 'PROCESSING') {
                    $locked->update([
                        'disbursement_status' => 'FAILED',
                        'disbursement_failure_reason' => mb_substr($e->getMessage(), 0, 255),
                    ]);
                }
            });

            throw $e;
        }

        // Phase 3: Persist external reference & settlement state atomically under pessimistic row lock.
        DB::transaction(function () use ($result, $notificationService): void {
            $locked = WithdrawalRequest::where('id', $this->withdrawalId)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                return;
            }

            if (in_array($locked->disbursement_status, ['COMPLETED', 'REVERSED'], true)) {
                return;
            }

            $now = now();
            $updateData = [
                'disbursement_driver' => $result->driver,
                'disbursement_reference' => $result->referenceNo,
                'disbursement_status' => $result->status,
                'disbursement_failure_reason' => $result->failureReason,
                'disbursement_dispatched_at' => $now,
            ];

            if ($result->status === 'COMPLETED') {
                $updateData['status'] = 'APPROVED_PAID';
                $updateData['disbursement_settled_at'] = $now;
            }

            $locked->update($updateData);

            if ($result->status === 'COMPLETED') {
                $userId = (int) $locked->user_id;
                $wdCode = (string) $locked->withdraw_code;
                $netPayout = (float) $locked->net_payout;
                $bankName = (string) $locked->bank_name;
                $accountNumber = (string) $locked->account_number;
                $wdId = (int) $locked->id;
                $refNo = $result->referenceNo;

                DB::afterCommit(function () use ($notificationService, $userId, $wdCode, $netPayout, $bankName, $accountNumber, $wdId, $refNo): void {
                    $notificationService->notify(
                        userId: $userId,
                        category: 'withdrawal',
                        title: "Pencairan {$wdCode} Berhasil Ditransfer",
                        body: 'Dana bersih Rp '.number_format($netPayout, 0, ',', '.')." telah masuk ke {$bankName} ({$accountNumber}). Ref: {$refNo}.",
                        actionUrl: '/seller/wallet',
                        refType: 'withdrawal',
                        refId: $wdId,
                    );
                });
            }
        });
    }

    public function failed(Throwable $exception): void
    {
        $withdrawal = WithdrawalRequest::find($this->withdrawalId);

        app(OpsAlertDispatcherService::class)->dispatch(
            severity: OpsAlertDispatcherService::SEVERITY_WARNING,
            title: 'Auto-Disbursement Job Exhausted Retries',
            message: 'Pengiriman pencairan dana gagal setelah beberapa percobaan: '.mb_substr($exception->getMessage(), 0, 200),
            dedupKey: 'disbursement_job_failed:'.$this->withdrawalId,
            context: [
                'withdrawal_id' => $this->withdrawalId,
                'withdraw_code' => $withdrawal !== null ? $withdrawal->withdraw_code : '-',
                'driver' => (string) config('nexatrade.disbursement.driver', 'manual'),
                'error' => mb_substr($exception->getMessage(), 0, 255),
            ],
        );
    }
}
