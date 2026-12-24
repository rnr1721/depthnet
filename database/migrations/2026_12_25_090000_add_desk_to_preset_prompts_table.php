<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * preset_prompts.desk — the second half of a prompt: what the agent has before
 * its eyes this cycle, as opposed to who it is (content).
 *
 * Rendered every cycle and placed at the end of the request, so data that
 * changes all the time does not make the provider's prompt cache useless.
 * Deliberately not part of the version history: that one is about identity.
 *
 * NULL = no desk; the prompt behaves exactly as before.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('preset_prompts', function (Blueprint $table) {
            $table->longText('desk')->nullable()->after('content');
        });
    }

    public function down(): void
    {
        Schema::table('preset_prompts', function (Blueprint $table) {
            $table->dropColumn('desk');
        });
    }
};
