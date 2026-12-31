<?php

/*
|--------------------------------------------------------------------------
| Subscriptions & billing
|--------------------------------------------------------------------------
|
| Plans here are the *starting* catalogue: PlanSeeder creates any plan that
| doesn't exist yet and never overwrites one the platform admin has edited.
| Prices are in INR, per month, before GST.
|
*/

return [

    'currency' => 'INR',

    // Plan gating (modules, quotas, trial notices). On for the SaaS product; set
    // BILLING_ENFORCE=false only for a single-client install where every module is on.
    'enforce' => (bool) env('BILLING_ENFORCE', true),

    'trial_days' => (int) env('BILLING_TRIAL_DAYS', 14),

    // New tenants start their trial on this plan.
    'trial_plan' => env('BILLING_TRIAL_PLAN', 'growth'),

    // Where an organisation lands when its trial ends unpaid or a paid plan lapses.
    'free_plan' => 'free',

    // Days after an invoice falls due before the subscription is past due.
    'grace_days' => (int) env('BILLING_GRACE_DAYS', 7),

    /*
    | Billing cycles: how many months a period covers and how many of them
    | are charged (6 months for the price of 5.5 = 8% off; a year for 10 = 17% off).
    */
    'cycles' => [
        'monthly' => ['label' => 'Monthly', 'months' => 1, 'months_charged' => 1],
        'half_yearly' => ['label' => '6 months', 'months' => 6, 'months_charged' => 5.5],
        'yearly' => ['label' => 'Yearly', 'months' => 12, 'months_charged' => 10],
    ],

    // Kept for older callers: yearly billing, 12 months for the price of this many.
    'yearly_months_charged' => 10,

    // Signup email verification.
    'otp' => [
        'ttl_minutes' => 10,
        'max_attempts' => 5,
        'resend_seconds' => 60,
        'token_ttl_minutes' => 60,
    ],

    // Self-serve sign-up from the login page.
    'public_signup' => (bool) env('PUBLIC_SIGNUP', true),

    // Fallback when the Free plan row is missing (it is seeded on deploy).
    'free_features' => ['core', 'self_service'],

    'plans' => [
        // Free forever: small teams, one location, web only. The mobile app is for paid plans.
        'free' => [
            'name' => 'Free',
            'description' => 'For small teams getting started: attendance, leave and employee records on the web.',
            'base_price' => 0,
            'per_employee_price' => 0,
            'included_employees' => 10,
            'features' => ['core', 'self_service', 'shifts', 'certificates'],
            'limits' => ['branches' => 1, 'employees' => 10],
            'sort_order' => 0,
        ],
        'starter' => [
            'name' => 'Starter',
            'description' => 'One location: attendance, leave, shifts, the mobile app and biometric devices.',
            'base_price' => 999,
            'per_employee_price' => 49,
            'included_employees' => 20,
            'features' => ['core', 'self_service', 'geofence', 'mobile_app', 'biometric', 'shifts', 'shift_swaps', 'certificates', 'helpdesk', 'enquiries'],
            'limits' => ['branches' => 1, 'employees' => 50],
            'sort_order' => 1,
        ],
        'growth' => [
            'name' => 'Growth',
            'description' => 'Multi-branch payroll with PF / ESI / PT / TDS, separate legal entities and SMS & WhatsApp alerts.',
            'base_price' => 1999,
            'per_employee_price' => 69,
            'included_employees' => 25,
            'features' => ['core', 'self_service', 'geofence', 'mobile_app', 'biometric', 'shifts', 'shift_swaps', 'certificates', 'helpdesk', 'enquiries',
                'payroll', 'statutory', 'tax_declarations', 'notifications', 'audit_log', 'multi_branch'],
            'limits' => ['branches' => 10, 'employees' => 500],
            'sort_order' => 2,
        ],
        'enterprise' => [
            'name' => 'Enterprise',
            'description' => 'Everything, unlimited branches and people, AI insights.',
            'base_price' => 4999,
            'per_employee_price' => 89,
            'included_employees' => 50,
            'features' => ['core', 'self_service', 'geofence', 'mobile_app', 'biometric', 'shifts', 'shift_swaps', 'certificates', 'helpdesk', 'enquiries',
                'payroll', 'statutory', 'tax_declarations', 'notifications', 'audit_log', 'multi_branch', 'insights'],
            'limits' => ['branches' => null, 'employees' => null],
            'sort_order' => 3,
        ],
        // Organisations that were on the product before billing existed: every module they
        // used then, no limits, never invoiced. Helpdesk, AI insights, shift swaps and tax
        // declarations were switched off for them; the platform admin can add them per plan.
        'legacy' => [
            'name' => 'Founding customer',
            'description' => 'Every module, no limits — for organisations from before plans existed.',
            'base_price' => 0,
            'per_employee_price' => 0,
            'included_employees' => 0,
            'features' => ['core', 'self_service', 'geofence', 'mobile_app', 'biometric', 'shifts', 'certificates', 'payroll', 'statutory',
                'notifications', 'audit_log', 'multi_branch', 'enquiries'],
            'limits' => ['branches' => null, 'employees' => null],
            'is_public' => false,
            'sort_order' => 99,
        ],
    ],

    /*
    | The seller on invoices (the platform operator), and GST.
    */
    'seller' => [
        'name' => env('BILLING_SELLER_NAME', 'Sysnac Technologies'),
        'address' => env('BILLING_SELLER_ADDRESS', ''),
        'state' => env('BILLING_SELLER_STATE', 'Kerala'),
        'gstin' => env('BILLING_SELLER_GSTIN'),
        'email' => env('BILLING_SELLER_EMAIL', env('MAIL_FROM_ADDRESS')),
        'bank_details' => env('BILLING_BANK_DETAILS'), // shown on invoices for bank transfers
    ],

    'gst_rate' => 18,
    'sac_code' => env('BILLING_SAC_CODE', '998314'),
    'invoice_prefix' => env('BILLING_INVOICE_PREFIX', 'PNX'),

    // Online payments (optional). Without keys, invoices are settled offline.
    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],

];
