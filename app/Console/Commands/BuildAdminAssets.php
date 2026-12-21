<?php

namespace App\Console\Commands;

use App\Support\AdminCurrencyAssets;
use Illuminate\Console\Command;

class BuildAdminAssets extends Command
{
    protected $signature = 'xboard:admin-assets';
    protected $description = '生成管理后台资源';

    public function handle(): int
    {
        try {
            AdminCurrencyAssets::publish();
        } catch (\Exception $e) {
            $this->warn('生成管理后台资源失败。' . $e->getMessage());
            return self::FAILURE;
        }
        $this->info('已生成管理后台资源');
        return self::SUCCESS;
    }
}
