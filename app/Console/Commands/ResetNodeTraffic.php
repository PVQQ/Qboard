<?php

namespace App\Console\Commands;

use App\Services\NodeTrafficCycle;
use Illuminate\Console\Command;

class ResetNodeTraffic extends Command
{
    protected $signature = 'reset:node-traffic';
    protected $description = '按节点设置重置当前周期的上下行流量';

    public function handle(): int
    {
        $this->info('已重置节点数 ' . NodeTrafficCycle::resetDue());
        return self::SUCCESS;
    }
}
