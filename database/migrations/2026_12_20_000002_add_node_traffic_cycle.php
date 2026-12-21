<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            $table->smallInteger('traffic_reset_day')->default(0);
            $table->unsignedBigInteger('traffic_cycle_start')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            $table->dropColumn(['traffic_reset_day', 'traffic_cycle_start']);
        });
    }
};
