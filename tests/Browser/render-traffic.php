<?php

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$dir = storage_path('framework/testing/traffic-theme');
\Illuminate\Support\Facades\File::ensureDirectoryExists($dir . '/assets');
\App\Support\TrafficTheme::publish($dir);
echo view()->file(base_path('theme/Xboard/dashboard.blade.php'), [
    'title' => 'Xboard', 'version' => 'demo', 'theme' => 'Xboard',
    'description' => 'Xboard', 'logo' => '',
    'theme_config' => ['background_url'=>'', 'custom_html'=>''],
])->render();
