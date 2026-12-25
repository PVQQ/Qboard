<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_translation', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->string('item', 191);
            $table->string('language', 8);
            // Empty until the translation is complete.
            $table->longText('fields')->nullable();
            // The translated parts by the hash of their original. After a change, only new parts are translated.
            $table->longText('segments')->nullable();
            $table->char('source_hash', 64)->nullable();
            $table->boolean('edited')->default(false);
            $table->unsignedInteger('failed')->default(0);
            $table->integer('created_at');
            $table->integer('updated_at');
            $table->unique(['type', 'item', 'language']);
        });

        Schema::create('v2_page', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 32)->unique();
            $table->string('language', 8);
            $table->string('title');
            $table->longText('body');
            $table->boolean('translate')->default(true);
            $table->boolean('show')->default(false);
            $table->integer('created_at');
            $table->integer('updated_at');
        });

        Schema::table('v2_knowledge', function (Blueprint $table) {
            $table->boolean('translate')->default(false)->comment('Shown in every language');
        });
        // These articles are already shown to everyone. With several languages, the articles are translations of each other.
        if (DB::table('v2_knowledge')->distinct()->count('language') === 1) {
            DB::table('v2_knowledge')->update(['translate' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('v2_knowledge', fn (Blueprint $table) => $table->dropColumn('translate'));
        Schema::dropIfExists('v2_page');
        Schema::dropIfExists('v2_translation');
    }
};
