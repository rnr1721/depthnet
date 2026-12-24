<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What to do with a preset's old messages (see MessageCleaner):
 *
 *   message_cleanup       keep (default) | prompts | delete
 *   message_cleanup_days  how old a message must be
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('ai_presets', function (Blueprint $table) {
            $table->string('message_cleanup', 16)->default('keep');
            $table->unsignedSmallInteger('message_cleanup_days')->default(30);
        });
    }

    public function down(): void
    {
        Schema::table('ai_presets', function (Blueprint $table) {
            $table->dropColumn(['message_cleanup', 'message_cleanup_days']);
        });
    }
};
