<?php

return [
    'mock_mode' => env('SES_MOCK_MODE', true),
    'default_region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    'default_configuration_set' => env('AWS_SES_CONFIGURATION_SET', 'vistaran-tracking'),
    'company_name' => env('COMPANY_NAME', 'Vistaran Technologies'),
    'company_address' => env('COMPANY_ADDRESS', '123 Business Park, Mumbai, MH 400001, India'),
    'safety_thresholds' => [
        'bounce_warning_pct' => 2.0,
        'bounce_critical_pct' => 5.0,
        'complaint_warning_pct' => 0.05,
        'complaint_critical_pct' => 0.1,
    ],
];
