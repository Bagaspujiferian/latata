<?php

$midtransIsProduction = (bool) env('MIDTRANS_IS_PRODUCTION', false);

return [
    'app_brand' => 'NexaTrade Enterprise Engine',
    'demo_switcher_enabled' => (bool) env('NEXATRADE_DEMO_SWITCHER', env('APP_ENV', 'local') !== 'production'),

    'midtrans' => [
        'payment_driver' => env('NEXATRADE_PAYMENT_DRIVER', 'simulation'),
        'is_production' => $midtransIsProduction,
        'merchant_id' => env('MIDTRANS_MERCHANT_ID', 'G000000000'),
        'server_key' => env('MIDTRANS_SERVER_KEY', 'SB-Mid-server-NexaTradeEnterpriseKey2026'),
        'client_key' => env('MIDTRANS_CLIENT_KEY', 'SB-Mid-client-NexaTradeEnterpriseKey2026'),
        'snap_api_url' => $midtransIsProduction
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions',
        'core_api_url' => $midtransIsProduction
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com',
        'snap_js_url' => $midtransIsProduction
            ? 'https://app.midtrans.com/snap/snap.js'
            : 'https://app.sandbox.midtrans.com/snap/snap.js',
    ],

    'digiflazz' => [
        'username' => env('DIGIFLAZZ_USERNAME', 'nexatrade_h2h_prod'),
        'api_key' => env('DIGIFLAZZ_API_KEY', 'digiflazz_secret_key_nexatrade_2026'),
        'webhook_secret' => env('DIGIFLAZZ_WEBHOOK_SECRET', 'digiflazz_webhook_secret_nexatrade_2026'),
        'endpoint' => env('DIGIFLAZZ_ENDPOINT', 'https://api.digiflazz.com/v1/transaction'),
        'simulate_live_dispatch' => (bool) env('DIGIFLAZZ_SIMULATE', true),
    ],

    'gateway_fees' => [
        'qris' => 1500.00,
        'bca_va' => 4000.00,
        'bri_va' => 4000.00,
        'gopay' => 2000.00,
        'wallet_full' => 0.00,
        'hybrid_wallet_qris' => 1500.00,
        'hybrid_wallet_bca_va' => 4000.00,
        'hybrid_wallet_bri_va' => 4000.00,
        'hybrid_wallet_gopay' => 2000.00,
    ],

    'mdr_rates' => [
        'qris' => ['type' => 'percent', 'rate' => 0.007, 'flat' => 0.00],
        'bank_transfer' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 4000.00],
        'virtual_account' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 4000.00],
        'echannel' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 4000.00],
        'permata' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 4000.00],
        'bca_va' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 4000.00],
        'bni_va' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 4000.00],
        'bri_va' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 4000.00],
        'gopay' => ['type' => 'percent', 'rate' => 0.02, 'flat' => 0.00],
        'shopeepay' => ['type' => 'percent', 'rate' => 0.02, 'flat' => 0.00],
        'ewallet' => ['type' => 'percent', 'rate' => 0.02, 'flat' => 0.00],
        'credit_card' => ['type' => 'percent_plus_flat', 'rate' => 0.029, 'flat' => 2000.00],
        'cstore' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 5000.00],
        'midtrans_snap' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 4000.00],
        'wallet' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 0.00],
        'wallet_full' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 0.00],
        'simulation' => ['type' => 'flat', 'rate' => 0.0, 'flat' => 0.00],
    ],

    'withdrawal_admin_fee' => 2500.00,
    'withdrawal_min_amount' => 10000.00,
    'withdrawal_maker_checker_threshold' => (float) env('NEXATRADE_WITHDRAWAL_MAKER_CHECKER_THRESHOLD', 5000000),
    'invoice_expiry_minutes' => 30,
    'flash_sale_invoice_ttl_minutes' => (int) env('NEXATRADE_FLASH_SALE_TTL_MINUTES', 15),
    'max_unpaid_invoices_per_buyer' => (int) env('NEXATRADE_MAX_UNPAID_INVOICES', 3),
    'auto_complete_hours' => 24,
    'sla_badge_threshold_minutes' => 10.00,

    'alerts' => [
        'driver' => env('NEXATRADE_ALERT_DRIVER', 'log'),
        'telegram_bot_token' => env('NEXATRADE_TELEGRAM_BOT_TOKEN'),
        'telegram_chat_id' => env('NEXATRADE_TELEGRAM_CHAT_ID'),
        'discord_webhook_url' => env('NEXATRADE_DISCORD_WEBHOOK_URL'),
        'cooldown_seconds' => (int) env('NEXATRADE_ALERT_COOLDOWN_SECONDS', 900),
        'failed_jobs_threshold' => (int) env('NEXATRADE_FAILED_JOBS_THRESHOLD', 5),
    ],

    'otp_gateway' => [
        'whatsapp_driver' => env('NEXATRADE_WHATSAPP_DRIVER', 'log'),
        'fonnte_token' => env('NEXATRADE_FONNTE_TOKEN'),
        'fonnte_endpoint' => env('NEXATRADE_FONNTE_ENDPOINT', 'https://api.fonnte.com/send'),
        'resend_cooldown_seconds' => (int) env('NEXATRADE_OTP_COOLDOWN_SECONDS', 60),
        'max_per_target_per_hour' => (int) env('NEXATRADE_OTP_MAX_PER_TARGET_HOUR', 5),
        'max_per_ip_per_hour' => (int) env('NEXATRADE_OTP_MAX_PER_IP_HOUR', 15),
    ],

    'disbursement' => [
        'driver' => env('NEXATRADE_DISBURSEMENT_DRIVER', 'manual'),
        'iris_base_url' => env('NEXATRADE_IRIS_BASE_URL', 'https://app.sandbox.midtrans.com/iris/api/v1'),
        'iris_creator_key' => env('NEXATRADE_IRIS_CREATOR_KEY'),
        'iris_webhook_secret' => env('NEXATRADE_IRIS_WEBHOOK_SECRET'),
    ],

    'backup' => [
        'disk' => env('NEXATRADE_BACKUP_DISK', 'local'),
        'directory' => env('NEXATRADE_BACKUP_DIR', 'backups/database'),
        'encryption_key' => env('NEXATRADE_BACKUP_ENCRYPTION_KEY'),
        'retention_days' => (int) env('NEXATRADE_BACKUP_RETENTION_DAYS', 14),
        'mysqldump_binary' => env('NEXATRADE_MYSQLDUMP_BINARY', 'mysqldump'),
    ],
];
