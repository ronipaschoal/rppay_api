<?php

declare(strict_types=1);

namespace RpPay;

require __DIR__ . '/src/Http.php';
require __DIR__ . '/src/Auth.php';
require __DIR__ . '/src/Migrator.php';
require __DIR__ . '/src/AppAuth.php';
require __DIR__ . '/src/Account.php';
require __DIR__ . '/src/Preview.php';
require __DIR__ . '/src/Resource.php';
require __DIR__ . '/src/Resources.php';
require __DIR__ . '/src/App.php';

$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":"API não configurada"}';
    exit;
}

App::run(require $configFile, Request::fromGlobals());
