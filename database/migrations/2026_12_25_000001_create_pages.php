<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_page', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 32)->unique();
            $table->string('language', 8);
            $table->string('title');
            $table->longText('body');
            $table->boolean('show')->default(false);
            $table->integer('created_at');
            $table->integer('updated_at');
        });

        Schema::table('v2_knowledge', function (Blueprint $table) {
            $table->boolean('all_languages')->default(false)->comment('Shown to members of every language');
        });
        // Articles in a single language are already shown to everyone. With several, each article has a copy for each language.
        $languages = DB::table('v2_knowledge')->where('show', true)->distinct()->pluck('language');
        if ($languages->count() === 1) {
            DB::table('v2_knowledge')->where('language', $languages->first())->update(['all_languages' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('v2_knowledge', fn (Blueprint $table) => $table->dropColumn('all_languages'));
        Schema::dropIfExists('v2_page');
    }
};
