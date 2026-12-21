<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v2_stat_user_server', function (Blueprint $table) {
            $table->unsignedBigInteger('server_id');
            $table->unsignedBigInteger('user_id');
            $table->integer('record_at');
            $table->decimal('server_rate', 10, 2);
            $table->bigInteger('raw_u');
            $table->bigInteger('raw_d');
            $table->bigInteger('u');
            $table->bigInteger('d');
            $table->primary(['user_id', 'record_at', 'server_id', 'server_rate']);
            $table->index(['server_id', 'record_at']);
            $table->index('record_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_stat_user_server');
    }
};
