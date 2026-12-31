<?php
// Copy this file to config.php and set your database account.
return [
    'db_host' => '127.0.0.1',
    'db_port' => 3306,
    'db_name' => 'psu_cms_admin',
    'db_user' => 'root',
    'db_pass' => '',
    // Set to true when served over HTTPS. Other computers cannot sign in while this is false.
    'secure_cookie' => false,
    // Where the admin pages check who is signed in. Change it if the API is not on port 8001.
    'internal_api_url' => 'http://127.0.0.1:8001/api',
    // Web addresses the API answers to besides localhost, without http:// or a port.
    // Example: ['cms.example.edu.ph']
    'allowed_hosts' => [],
    // IP addresses of reverse proxies in front of the API. Leave empty without one.
    // A listed proxy must set X-Forwarded-For and X-Forwarded-Proto. Example: ['127.0.0.1']
    'trusted_proxies' => [],
    'allowed_origins' => [
        'http://localhost', 'http://127.0.0.1',
        'http://localhost:8000', 'http://127.0.0.1:8000',
        'http://localhost:5500', 'http://127.0.0.1:5500',
    ],
];
