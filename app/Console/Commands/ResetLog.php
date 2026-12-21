<?php

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Services\TrafficUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Command;

class ResetLog extends Command
{
    protected $builder;
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:log';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '清空日志';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $cutoff = strtotime('-2 month', time());
        StatUser::where('record_at', '<', $cutoff)->delete();
        StatServer::where('record_at', '<', $cutoff)->delete();
        DB::table(TrafficUsage::TABLE)->where('record_at', '<', $cutoff)->delete();
        AdminAuditLog::where('created_at', '<', strtotime('-3 month', time()))->delete();
    }
}
