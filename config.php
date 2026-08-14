<?php
declare(strict_types=1);

return [
    'name' => 'HeliosTracker',
    'base_url' => 'https://expenses.quantumnet.space',
    'storage' => getenv('MYEXPENSES_STORAGE') ?: __DIR__ . '/.storage',
    'currency' => 'GBP',
    'timezone' => 'Europe/London',
    'session_name' => 'myexpenses_session',
    'registration_enabled' => true,
    'receipt_max_bytes' => 5 * 1024 * 1024,
];
