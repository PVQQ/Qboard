<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CheckNodeMigration extends Command
{
    protected $signature = 'qboard:preflight';
    protected $description = '检查现有面板是否依赖机器模式，不修改数据库';

    public function handle(): int
    {
        if (!Schema::hasTable('v2_server')) {
            $this->error('未找到现有节点表，请检查数据库连接和版本。新站请使用安装命令。');
            return self::FAILURE;
        }

        $bound = Schema::hasColumn('v2_server', 'machine_id')
            ? DB::table('v2_server')->whereNotNull('machine_id')->count() : 0;
        $active = Schema::hasTable('v2_server_machine')
            ? DB::table('v2_server_machine')->where('is_active', true)->count() : 0;
        if ($bound || $active) {
            $this->error("检测到 {$bound} 个绑定节点、{$active} 台已启用的托管服务器。请在原面板完成独立节点对接并验证，再解除绑定和停用机器模式。");
            return self::FAILURE;
        }

        $this->info('未发现机器模式依赖。切换前请逐个核对节点编号、协议和端口。');
        return self::SUCCESS;
    }
}
