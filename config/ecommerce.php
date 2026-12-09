<?php

// config/ecommerce.php

return [

    /*
    |--------------------------------------------------------------------------
    | Store Identity
    |--------------------------------------------------------------------------
    */
    'store_name'     => env('STORE_NAME', 'ZShop'),
    'store_email'    => env('STORE_EMAIL', 'info@zshop.com'),
    'store_phone'    => env('STORE_PHONE', '+8801700000000'),
    'frontend_url'   => env('FRONTEND_URL', 'http://localhost:3000'),

    // When an active product's content (not price/stock) changes, send it back for review.
    'require_moderation_on_content_change' => env('CATALOG_REQUIRE_MODERATION_ON_CONTENT_CHANGE', true),
    'vendor_url'     => env('VENDOR_URL', 'http://localhost:3003'),

    // How long a staff invitation link stays usable before the owner must re-issue it.
    'vendor_staff_invitation_ttl_days' => env('VENDOR_STAFF_INVITATION_TTL_DAYS', 7),
    'admin_url'      => env('ADMIN_URL', 'http://localhost:3001'),
    'admin_email'    => env('ADMIN_EMAIL', 'admin@gmail.com'),

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    */
    'currency'        => env('STORE_CURRENCY', 'BDT'),
    'currency_symbol' => env('STORE_CURRENCY_SYMBOL', '৳'),

    /*
    |--------------------------------------------------------------------------
    | Pagination Defaults
    |--------------------------------------------------------------------------
    */
    'pagination' => [
        'products_per_page' => env('PRODUCTS_PER_PAGE', 20),
        'orders_per_page'   => 15,
        'reviews_per_page'  => 10,
        'users_per_page'    => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Cart
    |--------------------------------------------------------------------------
    */
    'cart' => [
        'guest_expiry_days' => 7,
        'user_expiry_days'  => 30,
        'max_quantity'      => 100,

        // P6: how long a cart line may hold flash-sale pool units before the
        // abandoned-cart sweep returns them to the pool.
        'flash_reservation_minutes' => (int) env('CART_FLASH_RESERVATION_MINUTES', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Shipping
    |--------------------------------------------------------------------------
    */
    'shipping' => [
        'default_charge'   => env('SHIPPING_CHARGE', 60),
        'free_over'        => env('FREE_SHIPPING_OVER', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tax
    |--------------------------------------------------------------------------
    |
    | Rates live in `tax_rates` (see TaxSeeder). The default below only answers when
    | no active rate matches a destination: 0.00 reproduces what the old hardcoded
    | map returned for an unknown country, so a missing rate never invents a charge.
    */
    'tax' => [
        'default_rate' => env('TAX_DEFAULT_RATE', 0.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payments
    |--------------------------------------------------------------------------
    |
    | A hosted payment session is a reservation: it holds the order while the
    | customer is on the provider page. After `session_ttl_minutes` the attempt is
    | expired, a late callback can no longer settle it, and the customer may start
    | a fresh attempt for the same order.
    */
    'payments' => [
        'session_ttl_minutes' => (int) env('PAYMENT_SESSION_TTL_MINUTES', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | RBAC
    |--------------------------------------------------------------------------
    |
    | Roles that may enter the admin surface at all. Each admin route still
    | declares its own `permission:` middleware, so this list only decides who is
    | staff; add a role here rather than editing the middleware.
    */
    'rbac' => [
        'admin_roles' => [
            'super-admin',
            'admin',
            'moderator',
            'finance',
            'support',
            'catalog-manager',
            'order-manager',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Images
    |--------------------------------------------------------------------------
    */
    'image' => [
        'product_disk'     => 'public',
        'max_size_kb'      => 5120,
        'thumbnail_width'  => 300,
        'thumbnail_height' => 300,
        'gallery_width'    => 800,
        'gallery_height'   => 800,
    ],

    /*
    |--------------------------------------------------------------------------
    | Affiliate
    |--------------------------------------------------------------------------
    */
    'affiliate' => [
        'track_clicks'  => env('AFFILIATE_TRACK_CLICKS', true),
        'redirect_delay'=> 0, // seconds before redirect
    ],

    /*
    |--------------------------------------------------------------------------
    | Vendor / Commission
    |--------------------------------------------------------------------------
    */
    'vendor' => [
        'default_commission_rate' => env('VENDOR_DEFAULT_COMMISSION_RATE', 10),
        'default_commission_type' => 'percentage',
        'max_staff_per_vendor' => env('VENDOR_MAX_STAFF', 10),
        'auto_approve' => env('VENDOR_AUTO_APPROVE', false),
        'max_document_size_kb' => 10240,
        'allowed_document_types' => ['trade_license', 'nid', 'bin', 'tin', 'passport'],
        'allowed_document_mimes' => 'jpg,jpeg,png,pdf',
    ],

    /*
    |--------------------------------------------------------------------------
    | Couriers (P4.3)
    |--------------------------------------------------------------------------
    |
    | One driver per courier slug. A courier with no entry here keeps working
    | through manual status updates; booking through the API is refused. The
    | Steadfast driver is off until its merchant credentials are provided, so a
    | default install never half-books a parcel.
    */
    'couriers' => [
        'drivers' => [
            'steadfast' => [
                'class'          => \Modules\Shipping\Services\Courier\SteadfastCourierDriver::class,
                'enabled'        => env('STEADFAST_DRIVER_ENABLED', false),
                'base_url'       => env('STEADFAST_BASE_URL', 'https://portal.packzy.com/api/v1'),
                'api_key'        => env('STEADFAST_API_KEY'),
                'secret_key'     => env('STEADFAST_SECRET_KEY'),
                'webhook_secret' => env('STEADFAST_WEBHOOK_SECRET'),
                'timeout'        => (int) env('STEADFAST_TIMEOUT_SECONDS', 15),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Features Flags
    |--------------------------------------------------------------------------
    */
    'features' => [
        // Reviews are tied to a delivered order; set to false to allow any review.
        'reviews_require_purchase' => env('REVIEWS_REQUIRE_PURCHASE', true),
        // P4.2: a delivery must be confirmed by the customer's delivery code or an
        // audited admin override before it can release commission. Off by default
        // so existing courier/vendor integrations keep working unchanged.
        'delivery_require_proof'    => env('DELIVERY_REQUIRE_PROOF', false),
        'delivery_otp_ttl_minutes'  => env('DELIVERY_OTP_TTL_MINUTES', 30),
        // P4.4: the hourly orders:check-sla run tells the seller (and the
        // escalation inbox) that an order missed its deadline. Off silences the
        // mail/database notification; the flag on the order is still written.
        'sla_notifications'        => env('SLA_NOTIFICATIONS', true),
        'sla_escalation_email'     => env('SLA_ESCALATION_EMAIL', null),
        // An open order whose deadline falls inside this window is "at risk".
        'sla_at_risk_hours'        => (int) env('SLA_AT_RISK_HOURS', 12),
        'review_auto_approve'      => false,
        'guest_checkout'           => true,
        'wishlist_for_guests'      => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | API Throttle
    |--------------------------------------------------------------------------
    */
    'throttle' => [
        'api'      => env('THROTTLE_API', '60,1'),       // 60 per minute
        'auth'     => env('THROTTLE_AUTH', '10,1'),      // 10 per minute
        'checkout' => env('THROTTLE_CHECKOUT', '5,1'),   // 5 per minute
        'search'   => env('THROTTLE_SEARCH', '30,1'),    // 30 per minute
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Retention
    |--------------------------------------------------------------------------
    |
    | `logs:prune` deletes a channel's rotated files once they are older than
    | that channel's `days` setting in config/logging.php. This is only the
    | fallback for a channel that declares no `days` of its own.
    |
    */
    'logs' => [
        'default_retention_days' => (int) env('LOG_RETENTION_DAYS', 14),
    ],

    /*
    |--------------------------------------------------------------------------
    | Backups (P7)
    |--------------------------------------------------------------------------
    |
    | `backups:create` writes a gzipped dump plus a manifest (checksum, driver,
    | one row count per table) into this directory; `backups:verify` proves it is
    | restorable. MySQL uses the `mysqldump`/`mysql` clients, SQLite a logical
    | dump, so both need only the database credentials already configured.
    |
    | `verify_database` names a throwaway database the nightly drill imports the
    | dump into and compares row counts against. Leave it empty to verify MySQL
    | backups structurally only. The name must differ from the live database and
    | contain `restore`, `verify`, `scratch` or `drill` — the drill drops it.
    |
    | `offsite` is where the copy that survives this machine goes. Set `disk` to
    | a filesystem disk from config/filesystems.php (an S3 bucket, for example)
    | and every finished dump is sealed with AES-256-GCM under `prefix` before it
    | is uploaded with its manifest. `key` is REQUIRED whenever `disk` is set:
    | without it the backup fails instead of uploading a readable database.
    |
    */
    'backups' => [
        'enabled'   => (bool) env('BACKUPS_ENABLED', true),
        'path'      => env('BACKUP_PATH', storage_path('backups')),
        'keep'      => (int) env('BACKUP_KEEP', 14),
        'mysqldump' => env('MYSQLDUMP_BINARY', 'mysqldump'),
        'mysql'     => env('MYSQL_BINARY', 'mysql'),

        'verify_database' => env('BACKUP_VERIFY_DATABASE'),

        'offsite' => [
            'disk'   => env('BACKUP_OFFSITE_DISK'),
            'prefix' => env('BACKUP_OFFSITE_PREFIX', 'backups'),
            'key'    => env('BACKUP_ENCRYPTION_KEY'),

            // The key the shipped copies were sealed with, used only by
            // `backups:rotate-key` to open them before re-sealing under `key`.
            // Remove it from the environment once the rotation reports success.
            'previous_key' => env('BACKUP_ENCRYPTION_KEY_PREVIOUS'),

            // Plaintext bytes per sealed chunk. A dump is encrypted and
            // uploaded one chunk at a time, so memory use follows this number,
            // not the size of the database.
            'chunk_bytes' => (int) env('BACKUP_CHUNK_BYTES', 1048576),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Alert Rules (P7)
    |--------------------------------------------------------------------------
    |
    | `alerts:check` measures one number per rule from the running application
    | and compares it with these thresholds: reaching `warning` is reported,
    | reaching `critical` makes the command exit 1 so a cron supervisor or
    | uptime monitor can page on it. `unit` only appears in the message. A rule
    | with no `warning` is binary — readiness is either green or not.
    |
    */
    'alerts' => [
        'enabled'   => (bool) env('ALERT_RULES_ENABLED', true),
        'recipient' => env('ALERT_EMAIL'),

        // How long a rule stays quiet after it has been emailed once, so an
        // hourly run does not send the same mail every hour.
        'repeat_minutes' => (int) env('ALERT_REPEAT_MINUTES', 240),

        // The directory `log_disk_mb` measures.
        'log_path' => env('ALERT_LOG_PATH', storage_path('logs')),

        'rules' => [
            'readiness' => [
                'label'    => 'Readiness',
                'unit'     => 'failing dependency(s)',
                'warning'  => null,
                'critical' => 1,
            ],
            'queue_backlog' => [
                'label'    => 'Queue backlog',
                'unit'     => 'waiting job(s)',
                'warning'  => (int) env('ALERT_QUEUE_BACKLOG_WARNING', 500),
                'critical' => (int) env('ALERT_QUEUE_BACKLOG_CRITICAL', 2000),
            ],
            'failed_jobs_24h' => [
                'label'    => 'Failed queue jobs (24h)',
                'unit'     => 'failure(s)',
                'warning'  => (int) env('ALERT_FAILED_JOBS_WARNING', 10),
                'critical' => (int) env('ALERT_FAILED_JOBS_CRITICAL', 50),
            ],
            'failed_payments_24h' => [
                'label'    => 'Failed payments (24h)',
                'unit'     => 'payment(s)',
                'warning'  => (int) env('ALERT_FAILED_PAYMENTS_WARNING', 10),
                'critical' => (int) env('ALERT_FAILED_PAYMENTS_CRITICAL', 50),
            ],
            'sla_breaches_open' => [
                'label'    => 'Open SLA breaches',
                'unit'     => 'order(s)',
                'warning'  => (int) env('ALERT_SLA_BREACHES_WARNING', 10),
                'critical' => (int) env('ALERT_SLA_BREACHES_CRITICAL', 50),
            ],
            'refund_rate_7d' => [
                'label'    => 'Refund rate (7d)',
                'unit'     => '%',
                'warning'  => (float) env('ALERT_REFUND_RATE_WARNING', 5),
                'critical' => (float) env('ALERT_REFUND_RATE_CRITICAL', 15),
            ],
            'log_disk_mb' => [
                'label'    => 'Log directory size',
                'unit'     => 'MB',
                'warning'  => (int) env('ALERT_LOG_DISK_WARNING_MB', 1024),
                'critical' => (int) env('ALERT_LOG_DISK_CRITICAL_MB', 4096),
            ],
            // Hours since the newest backup manifest. The nightly backup runs at
            // 01:30, so 36 hours means one run was missed and 60 means two: the
            // rule exists because a backup that stops running is silent.
            'backup_age_hours' => [
                'label'    => 'Backup age',
                'unit'     => 'h',
                'warning'  => (float) env('ALERT_BACKUP_AGE_WARNING_HOURS', 36),
                'critical' => (float) env('ALERT_BACKUP_AGE_CRITICAL_HOURS', 60),
            ],
        ],
    ],

];
