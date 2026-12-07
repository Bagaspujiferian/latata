<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdrawal_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('withdrawal_requests', 'disbursement_driver')) {
                $table->string('disbursement_driver', 32)->nullable()->after('processed_at');
            }
            if (! Schema::hasColumn('withdrawal_requests', 'disbursement_reference')) {
                $table->string('disbursement_reference', 100)->nullable()->unique()->after('disbursement_driver');
            }
            if (! Schema::hasColumn('withdrawal_requests', 'disbursement_status')) {
                $table->string('disbursement_status', 32)->nullable()->index()->after('disbursement_reference');
            }
            if (! Schema::hasColumn('withdrawal_requests', 'disbursement_failure_reason')) {
                $table->string('disbursement_failure_reason', 255)->nullable()->after('disbursement_status');
            }
            if (! Schema::hasColumn('withdrawal_requests', 'disbursement_dispatched_at')) {
                $table->timestamp('disbursement_dispatched_at')->nullable()->after('disbursement_failure_reason');
            }
            if (! Schema::hasColumn('withdrawal_requests', 'disbursement_settled_at')) {
                $table->timestamp('disbursement_settled_at')->nullable()->after('disbursement_dispatched_at');
            }
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE wallet_mutations MODIFY COLUMN mutation_type ENUM(
                'ESCROW_HOLD',
                'ESCROW_RELEASE',
                'ESCROW_REFUND_DEBIT',
                'BUYER_REFUND_CREDIT',
                'ZOMBIE_PAYMENT_REFUND',
                'LATE_PAYMENT_REFUND',
                'HYBRID_WALLET_HOLD',
                'HYBRID_EXPIRY_REFUND',
                'PAY_ORDER_FULL_WALLET',
                'WITHDRAW_HOLD',
                'WITHDRAW_REJECT_REFUND',
                'WITHDRAW_DISBURSEMENT_REVERSAL',
                'ADMIN_DEMO_TOPUP',
                'SECURITY_DEPOSIT_LOCK',
                'WARRANTY_CLAWBACK_DEBIT',
                'WARRANTY_BUYER_REFUND',
                'SELLER_DEBT_RECOVERY',
                'AD_CREDIT_PURCHASE',
                'WALLET_TOPUP',
                'DISPUTE_PARTIAL_REFUND',
                'DISPUTE_PARTIAL_RELEASE'
            ) NOT NULL");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::table('wallet_mutations')
                ->where('mutation_type', 'WITHDRAW_DISBURSEMENT_REVERSAL')
                ->update(['mutation_type' => 'WITHDRAW_REJECT_REFUND']);

            DB::statement("ALTER TABLE wallet_mutations MODIFY COLUMN mutation_type ENUM(
                'ESCROW_HOLD',
                'ESCROW_RELEASE',
                'ESCROW_REFUND_DEBIT',
                'BUYER_REFUND_CREDIT',
                'ZOMBIE_PAYMENT_REFUND',
                'LATE_PAYMENT_REFUND',
                'HYBRID_WALLET_HOLD',
                'HYBRID_EXPIRY_REFUND',
                'PAY_ORDER_FULL_WALLET',
                'WITHDRAW_HOLD',
                'WITHDRAW_REJECT_REFUND',
                'ADMIN_DEMO_TOPUP',
                'SECURITY_DEPOSIT_LOCK',
                'WARRANTY_CLAWBACK_DEBIT',
                'WARRANTY_BUYER_REFUND',
                'SELLER_DEBT_RECOVERY',
                'AD_CREDIT_PURCHASE',
                'WALLET_TOPUP',
                'DISPUTE_PARTIAL_REFUND',
                'DISPUTE_PARTIAL_RELEASE'
            ) NOT NULL");
        }

        Schema::table('withdrawal_requests', function (Blueprint $table): void {
            if (Schema::hasColumn('withdrawal_requests', 'disbursement_reference')) {
                $table->dropUnique(['disbursement_reference']);
            }
            if (Schema::hasColumn('withdrawal_requests', 'disbursement_status')) {
                $table->dropIndex(['disbursement_status']);
            }

            $cols = array_values(array_filter(
                [
                    'disbursement_driver',
                    'disbursement_reference',
                    'disbursement_status',
                    'disbursement_failure_reason',
                    'disbursement_dispatched_at',
                    'disbursement_settled_at',
                ],
                static fn (string $c): bool => Schema::hasColumn('withdrawal_requests', $c),
            ));

            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
