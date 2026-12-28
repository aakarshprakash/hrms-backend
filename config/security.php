<?php

return [

    'two_factor' => [
        // 2FA is opt-in from Password & security. Set true to make owners, platform
        // admins and holders of the permissions below enrol before using the API.
        'enforce' => (bool) env('TWO_FACTOR_ENFORCE', false),

        // Seconds a login challenge token stays valid.
        'challenge_ttl' => 300,

        // Holding any of these makes 2FA mandatory.
        'required_permissions' => [
            'payroll.finalize',
            'payroll.export',
            'employees.sensitive',
            'roles.manage',
            'users.manage',
        ],
    ],

    'step_up' => [
        // Bank export, payroll finalize/reopen, role and password admin need a
        // fresh password or code confirmation on the current token.
        'enforce' => (bool) env('STEP_UP_ENFORCE', true),

        // Minutes a confirmation stays valid.
        'ttl_minutes' => 15,
    ],

    'session' => [
        // Web tokens idle longer than this are deleted (shared shop PCs).
        'idle_minutes' => (int) env('SESSION_IDLE_MINUTES', 30),

        // Mobile app tokens (phone is personal and PIN-locked) get a longer window.
        'mobile_idle_days' => (int) env('SESSION_MOBILE_IDLE_DAYS', 30),

        // A login from a device + IP not seen for this long emails the user.
        'new_device_lookback_days' => 90,
    ],

    'audit' => [
        // One pii_viewed entry per viewer and employee within this window.
        'pii_view_throttle_minutes' => 60,
    ],

];
