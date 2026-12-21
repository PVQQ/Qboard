<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo view('admin', [
    'title' => 'Xboard',
    'version' => 'demo',
    'secure_path' => 'demo',
    'logo' => '',
    'currency' => $argv[1],
    'currencySymbol' => $argv[2],
])->render();
