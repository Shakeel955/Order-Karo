<?php
declare(strict_types=1);

/**
 * Application defaults. Values the Admin can change live in the settings table
 * (see Settings) and are listed under "settings" with their defaults.
 */

return [
    'name' => 'Order Karo',
    'timezone' => App\Core\Env::get('APP_TIMEZONE', 'Asia/Karachi'),

    'uploads' => [
        'dir' => (string) (App\Core\Env::get('UPLOAD_DIR') ?: BASE_PATH . '/public/uploads'),
        'url' => rtrim((string) (App\Core\Env::get('UPLOAD_URL') ?: '/uploads'), '/'),
        'image_max_kb' => 2048,                       // ADM-02
        'image_types' => ['jpg', 'jpeg', 'png', 'webp'],
        'image_max_width' => 800,                     // detail image
        'thumb_width' => 320,                         // card image (needs the GD extension)
    ],

    // Admin-changeable settings: key => [default, label, unit, minimum, maximum]
    'settings' => [
        'cafe_name'                => ['Order Karo', 'Cafe name', '', 2, 60],
        'order_number_prefix'      => ['A', 'Order number prefix', '', 1, 3],
        'unpaid_expiry_minutes'    => [20, 'Unpaid order expires after', 'min', 1, 1440],
        'payment_verify_minutes'   => [60, 'Submitted payment proof must be checked within', 'min', 5, 1440],
        'unpaid_alert_minutes'     => [10, 'Unpaid alert after', 'min', 1, 1440],
        'preorder_queue_minutes'   => [15, 'Pre-order enters kitchen', 'min before', 0, 240],
        'customer_session_minutes' => [30, 'Customer session', 'min', 5, 1440],
        'staff_session_hours'      => [8, 'Staff session', 'hours', 1, 72],
        'amber_after_minutes'      => [5, 'Amber after', 'min', 1, 240],
        'red_after_minutes'        => [10, 'Red after', 'min', 1, 480],
        'base_wait_minutes'        => [5, 'Base wait time', 'min', 1, 120],
        'approval_threshold_paisa' => [200000, 'Approval above', 'Rs', 0, 100000000],
        'price_change_approval_pct' => [20, 'Price change needing approval', '%', 0, 100],
        'signup_approval'          => [false, 'New sign-ups need Admin approval', '', 0, 1],
        // Phase 2: pre-orders, abuse limits, receipts
        'preorder_min_minutes'     => [20, 'Pre-order at least', 'min ahead', 0, 1440],
        'preorder_max_hours'       => [24, 'Pre-order at most', 'hours ahead', 1, 168],
        'order_rate_limit_count'   => [5, 'Orders per customer in window', 'orders', 1, 100],
        'order_rate_window_minutes' => [10, 'Order rate window', 'min', 1, 1440],
        'max_awaiting_orders'      => [3, 'Awaiting-payment orders at once', 'orders', 1, 50],
        'api_rate_limit_per_minute' => [240, 'API calls per minute per account/IP', 'calls', 10, 10000],
        'receipt_footer'           => ['Thank you for ordering at Order Karo.', 'Receipt footer', '', 0, 120],
        'business_address'     => ['', 'Business address (printed on receipts)', '', 0, 120],
        'business_ntn'         => ['', 'NTN (printed on receipts)', '', 0, 20],
        'business_strn'        => ['', 'STRN / sales tax number (printed on receipts)', '', 0, 20],
        'guest_ordering_enabled' => [true, 'Let guests order from a table QR code without an account', '', 0, 1],
        // Phase 5: customer Android app (APK) download details
        'app_apk_url'          => ['', 'Android app (APK) download link', '', 0, 300],
        'app_version'          => ['', 'Android app version, for example 1.0.0', '', 0, 20],
        'app_size'             => ['', 'Android app size, for example 2.4 MB', '', 0, 20],
        'app_sha256'           => ['', 'APK file checksum (SHA-256, shown on the download card)', '', 0, 80],
        'app_changelog'        => ['', 'What is new in this app version', '', 0, 200],
        'app_package_name'     => ['', 'App package name, for example pk.orderkaro.app', '', 0, 100],
        'app_sha256_fingerprint' => ['', 'App signing key fingerprint (for full-screen opening)', '', 0, 100],
        // Phase 3: wallet, shifts, PIN, tax and discounts
        'wallet_topup_min_paisa'   => [10000, 'Wallet top-up minimum', 'paisa', 0, 100000000],
        'wallet_topup_max_paisa'   => [500000, 'Wallet top-up maximum', 'paisa', 0, 100000000],
        'shift_difference_threshold_paisa' => [20000, 'Shift difference needing a note above', 'paisa', 0, 100000000],
        'pin_window_minutes'       => [5, 'PIN stays valid for cash acceptance', 'min', 0, 60],
        'tax_rate_bp'              => [0, 'Tax rate (100 = 1%)', 'bp', 0, 10000],
        'prices_include_tax'       => [false, 'Menu prices include tax', '', 0, 1],
        'student_discount_pct'     => [0, 'Student discount', '%', 0, 90],
        'staff_discount_pct'       => [0, 'Staff discount', '%', 0, 90],
        // Phase 4: loyalty, groups, expiry
        'loyalty_rupees_per_point' => [10, 'Loyalty: 1 point per', 'Rs spent', 1, 1000],
        'loyalty_redeem_points'    => [100, 'Loyalty redemption block', 'points', 1, 100000],
        'loyalty_redeem_value_paisa' => [1000, 'Loyalty redemption value', 'paisa', 0, 100000000],
        'loyalty_expiry_months'    => [0, 'Loyalty points expire after (0 = never)', 'months', 0, 60],
        'loyalty_free_item_id'     => [0, 'Loyalty free item ID (0 = none)', '', 0, 1000000],
        'group_member_limit'       => [8, 'Group order member limit', 'members', 2, 50],
        'group_idle_minutes'       => [30, 'Group closes after no activity', 'min', 1, 1440],
        'expiry_alert_days'        => [3, 'Expiry alert within', 'days', 0, 90],
        // Phase 5: insights and fraud thresholds
        'reorder_window_days'      => [14, 'Reorder average-use window', 'days', 1, 90],
        'supplier_lead_days'       => [2, 'Supplier lead time', 'days', 0, 30],
        'slow_moving_threshold'    => [5, 'Slow-moving below', 'sold', 0, 1000],
        'slow_moving_days'         => [30, 'Slow-moving period', 'days', 1, 365],
        'also_added_enabled'       => [true, 'Show "also added" suggestions in cart', '', 0, 1],
        'fraud_refund_rate_pct'    => [20, 'Fraud: refund rate per taker above', '%', 1, 100],
        'fraud_cash_shortages'     => [3, 'Fraud: cash shortages in 30 days', 'shifts', 1, 50],
        'fraud_cancellations'      => [5, 'Fraud: paid cancellations in 30 days', 'orders', 1, 100],
        'fraud_manual_confirmations' => [10, 'Fraud: manual confirmations in 30 days', 'payments', 1, 500],
        'fraud_wallet_corrections' => [5, 'Fraud: wallet corrections in 30 days', 'entries', 1, 100],
        'opening_hours'            => [
            // 0 = Sunday ... 6 = Saturday. null = closed that day.
            ['08:00', '20:00'], ['08:00', '20:00'], ['08:00', '20:00'], ['08:00', '20:00'],
            ['08:00', '20:00'], ['08:00', '20:00'], ['10:00', '16:00'],
        ],
    ],

    'roles' => [
        'customer' => 'Customer',
        'order_taker' => 'Order Taker',
        'kitchen_staff' => 'Kitchen Staff',
        'admin' => 'Admin',
    ],

    // Where each role lands after signing in.
    'homes' => [
        'customer' => '/home',
        'order_taker' => '/counter',
        'kitchen_staff' => '/kitchen',
        'admin' => '/admin',
    ],

    'lockout' => [
        'max_attempts' => 5,        // P1-AUTH-08
        'minutes' => 15,
    ],

    'otp' => [
        'length' => 6,
        'minutes' => 5,             // P1-AUTH-10
        'max_attempts' => 5,
        'lock_minutes' => 15,
        'resend_seconds' => 60,
        'resend_per_hour' => 5,
    ],

    'reset' => [
        'minutes' => 15,            // P1-AUTH-11
    ],

    'password' => [
        'min_length' => 8,          // P1-AUTH-16
    ],

    // Reasons a customer can pick when cancelling (P3-CAN-08 uses this list later).
    'cancel_reasons' => ['Ordered by mistake', 'Waiting time is too long', 'Changed my mind', 'Other'],
];
