<?php
declare(strict_types=1);

/**
 * Copy this file to config.php and enter your database credentials.
 * Keep config.php out of version control.
 */
return [
    'db' => [
        // Existing deployments may keep their current database/schema names.
        'dsn'  => 'mysql:host=localhost;dbname=vp3;charset=utf8mb4',
        'user' => 'vp3_user',
        'pass' => 'change-me',
    ],

    'site' => [
        'name' => 'VP3',
        'email' => '',

        // Public origin used for security-sensitive outbound links and Stripe
        // Checkout/Portal callbacks. Use scheme + host only, no trailing slash.
        // Example: 'https://vp3.example.com'
        'base_url' => '',
        // Disable new persistent sign-ins and restoration separately from usage collection.
        // Existing sessions still check server revocation when either switch is off.
        'web_login_enabled' => true,
        'web_usage_enabled' => true,

        // Optional trusted OSRM base URL for opt-in companion driving estimates.
        // Example: 'https://routing.example.com'. An empty value disables ETA.
        'phone_route_osrm_url' => '',
        // Optional operator-managed Overpass API interpreter for On the Way.
        'phone_drive_overpass_url' => '',

        // Leave blank when the site lives at the domain root.
        // Example subfolder: '/vp3'
        'base_path' => '',

        // If true, contact/demo submissions are stored in the database AND
        // PHP mail() is attempted. Most production sites should use SMTP.
        'send_contact_email' => false,

        // Enables one-time VP3 password-reset emails. If omitted, the runtime
        // falls back to send_contact_email for backward compatibility.
        'send_password_reset_email' => false,

        // Optional verified Profile visitor email notifications. Uses the
        // configured site email/contact_email sender and trusted base_url.
        // Existing installations without this key inherit send_contact_email.
        'send_profile_reply_email' => false,
        // Verification mail limits per rolling hour; normal reply mail is
        // independently limited to the visitor's opted-in conversation.
        'profile_reply_verify_address_hourly_limit' => 5,
        'profile_reply_verify_browser_hourly_limit' => 10,
        'profile_reply_verify_owner_hourly_limit' => 100,
        'profile_reply_verify_site_hourly_limit' => 1000,

        // Campaigns & Rewards V1.21 delivery providers.
        // PHP mail remains the safe default; select SendGrid/Twilio explicitly.
        'send_campaign_email' => false,
        'campaign_email_from' => '',
        'campaign_email_provider' => 'php_mail', // php_mail | sendgrid
        'campaign_sendgrid_api_key' => '',
        'campaign_sendgrid_from_email' => '',
        'campaign_sendgrid_from_name' => '',
        'campaign_sendgrid_api_base' => 'https://api.sendgrid.com',
        // PEM-formatted ECDSA public key for SendGrid Signed Event Webhook.
        'campaign_sendgrid_webhook_public_key_pem' => '',
        'campaign_sms_provider' => '', // twilio
        'campaign_twilio_account_sid' => '',
        'campaign_twilio_auth_token' => '',
        'campaign_twilio_from_number' => '',
        'campaign_twilio_messaging_service_sid' => '',
        // Set when reverse proxies make the externally signed callback URL
        // differ from the request URL PHP can reconstruct.
        'campaign_webhook_base_url' => '',
    ],

    // HomeServer's trusted Remote Relay. Production must use HTTPS. The same
    // value may instead be supplied as VP3_HOMESERVER_RELAY_URL. HomeServer
    // itself connects outbound to the corresponding WSS /bridge endpoint.
    'homeserver' => [
        'relay_base_url' => 'https://relay.example.com',
    ],

    // VP3-owned physical hardware orders use the platform Stripe API key from
    // billing.stripe.secret_key (or STRIPE_SECRET_KEY), with a separate webhook.
    // Register /hardware-store-webhook.php for checkout.session.completed,
    // checkout.session.expired, checkout.session.async_payment_*, charge.refunded,
    // charge.dispute.created and charge.dispute.closed snapshot events.
    // Prices, stock, shipping and tax mode are configured in VP3 Store.
    'hardware_store' => [
        'stripe_webhook_secret' => '', // VP3_HARDWARE_STRIPE_WEBHOOK_SECRET
    ],

    // Simulation-only Operator worker registration. Explicit CLI install and per-owner grant required.
    // Keep the dedicated 32-byte random key in private config.php; never commit it.
    'operator_worker_registration' => [
        'enabled' => false,
        'master_key_hex' => '',
    ],

    // Optional OpenAI-compatible chat endpoint. Leave blank to use
    // VP3's built-in database/knowledge retrieval responses.
    'ai' => [
        'endpoint' => '',
        'api_key' => '',
        'model' => '',
    ],

    // Optional provider/model cost estimates for the AI Usage ledger. VP3 does
    // not ship mutable API prices as code. Add current rates you actually pay,
    // using provider:model keys. Wildcards such as "openai:*" are supported.
    // Example only — enter your own current rates before relying on estimates.
    'ai_cost_rates' => [
        // 'openai:gpt-example' => [
        //     'input_per_million_usd' => 0.00,
        //     'output_per_million_usd' => 0.00,
        // ],
    ],

    // Phase 5 calendar synchronization. The encryption key protects OAuth
    // access/refresh tokens at rest. Use a long random production secret and
    // keep it stable after users connect calendars. Every value can instead be
    // supplied by environment variables shown below.
    'calendar' => [
        'encryption_key' => '', // VP3_CALENDAR_ENCRYPTION_KEY
        'providers' => [
            'google' => [
                'client_id' => '',     // VP3_GOOGLE_CALENDAR_CLIENT_ID
                'client_secret' => '', // VP3_GOOGLE_CALENDAR_CLIENT_SECRET
            ],
            'microsoft' => [
                'client_id' => '',     // VP3_MICROSOFT_CALENDAR_CLIENT_ID
                'client_secret' => '', // VP3_MICROSOFT_CALENDAR_CLIENT_SECRET
                'tenant' => 'common',  // VP3_MICROSOFT_CALENDAR_TENANT
            ],
        ],
    ],

    // Connections provider credentials are server-only. Register the exact
    // HTTPS redirect URI with Google, including base_path when applicable.
    'connections' => [
        'gmail' => [
            'client_id' => '',     // VP3_GMAIL_CLIENT_ID
            'client_secret' => '', // VP3_GMAIL_CLIENT_SECRET
            'redirect_uri' => '',   // VP3_GMAIL_REDIRECT_URI · https://vp3.example.com/connection-oauth.php
            'push' => [ // Same values for the web server and the Cloud agent worker.
                'topic' => '', // projects/PROJECT/topics/vp3-gmail
                'subscription' => '', // projects/PROJECT/subscriptions/vp3-gmail
                'audience' => '', // Exact public HTTPS URL of api/gmail-push-v1.php
                'service_account' => '', // OIDC identity on the authenticated push subscription
            ],
        ],
        'youtube' => [
            'api_key' => '', // VP3_YOUTUBE_API_KEY · restrict to YouTube Data API v3
        ],
    ],

    // Phase 18 VP3 Video Meetings. The LiveKit API secret and meeting-worker
    // callback secret are server-only and must never be exposed to the browser.
    // Environment variables are preferred in production.
    'livekit' => [
        'url' => '',           // VP3_LIVEKIT_URL · wss://your-project.livekit.cloud
        'api_key' => '',       // VP3_LIVEKIT_API_KEY
        'api_secret' => '',    // VP3_LIVEKIT_API_SECRET
        'agent_name' => '',    // VP3_LIVEKIT_AGENT_NAME · explicit dispatch worker name
        'worker_secret' => '', // VP3_MEETING_WORKER_SECRET · separate long random callback secret
    ],

    // VP3 system/subscription billing is Stripe-only. These credentials are
    // platform billing credentials and are never used as a user's merchant
    // account for customer Commerce payments.
    'billing' => [
        'provider' => 'stripe',
        'currency' => 'usd',
        'stripe' => [
            'secret_key' => '',
            // Prepaid ads use /billing-webhook.php for checkout.session.completed and charge.refunded.
            'webhook_secret' => '',
            'allow_promotion_codes' => true,
            'automatic_tax' => false,
        ],
    ],

    // Phase 8 VP3 Commerce customer payments. This is intentionally separate
    // from VP3 system/subscription billing above. Users may connect multiple
    // merchant providers; each Team workspace has one primary provider selected
    // only by its workspace owner / Team Super Admin. Appointment is the first
    // fulfillment adapter, not the canonical commerce object.
    'commerce' => [
        'encryption_key' => '', // VP3_COMMERCE_ENCRYPTION_KEY
        'platform_fee_bps' => 0, // VP3_COMMERCE_PLATFORM_FEE_BPS
        'providers' => [
            'stripe' => [
                'secret_key' => '',       // VP3_COMMERCE_STRIPE_SECRET_KEY
                'connect_client_id' => '',// VP3_COMMERCE_STRIPE_CONNECT_CLIENT_ID
                'webhook_secret' => '',   // VP3_COMMERCE_STRIPE_WEBHOOK_SECRET
            ],
            'square' => [
                'application_id' => '',        // VP3_COMMERCE_SQUARE_APPLICATION_ID
                'client_secret' => '',         // VP3_COMMERCE_SQUARE_CLIENT_SECRET
                'webhook_signature_key' => '', // VP3_COMMERCE_SQUARE_WEBHOOK_SIGNATURE_KEY
                'environment' => 'sandbox',    // VP3_COMMERCE_SQUARE_ENVIRONMENT
            ],
            'paypal' => [
                'client_id' => '',      // VP3_COMMERCE_PAYPAL_CLIENT_ID
                'client_secret' => '',  // VP3_COMMERCE_PAYPAL_CLIENT_SECRET
                'partner_id' => '',     // VP3_COMMERCE_PAYPAL_PARTNER_ID
                'bn_code' => '',        // VP3_COMMERCE_PAYPAL_BN_CODE
                'webhook_id' => '',     // VP3_COMMERCE_PAYPAL_WEBHOOK_ID
                'environment' => 'sandbox', // VP3_COMMERCE_PAYPAL_ENVIRONMENT
            ],
        ],
    ],

    'uploads' => [
        'max_audio_bytes' => 25 * 1024 * 1024,
        'max_image_bytes' => 5 * 1024 * 1024,

        // REAPER project ZIPs are uploaded in small browser chunks.
        'max_stem_package_bytes' => 2 * 1024 * 1024 * 1024,
        'stem_chunk_bytes' => 8 * 1024 * 1024,

        // Private user camera/video/audio library limits.
        'max_user_photo_bytes' => 25 * 1024 * 1024,
        'max_user_recording_bytes' => 512 * 1024 * 1024,
        'max_user_video_bytes' => 4 * 1024 * 1024 * 1024,
    ],
];
