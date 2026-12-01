<?php
// Copy this file to config.php and fill in the real values.
// config.php is never committed to git and lives only on the server / local machine.

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'boviid',
        'user' => 'boviid',
        'pass' => 'change-me',
        'charset' => 'utf8mb4',
    ],

    // Turn off on production: hides PHP errors from the browser.
    'debug' => false,

    // Show the demo credentials block on the login page.
    // Docker demo: true. Production: false (no passwords on the login screen).
    'show_demo_logins' => false,

    // Default farm created by db/schema.sql.
    'farm_id' => 1,

    // Web Push VAPID settings. Keep the private key only in config.php.
    'push' => [
        'vapid_subject' => 'mailto:admin@example.com',
        'vapid_public_key' => '',
        'vapid_private_key' => '',
    ],
];
