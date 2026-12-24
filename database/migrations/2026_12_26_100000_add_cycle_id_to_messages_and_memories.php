<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * cycle_id — the thinking cycle a record was made in; the same id model_usage
 * has. Links a memory to the conversation it came from (see RemembersCycle).
 *
 * NULL = unknown: made outside a cycle, or before this column existed.
 */
return new class () extends Migration {
    private const TABLES = ['messages', 'vector_memories', 'agent_journal', 'person_memories'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('cycle_id', 26)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['cycle_id']);
                $table->dropColumn('cycle_id');
            });
        }
    }
};
