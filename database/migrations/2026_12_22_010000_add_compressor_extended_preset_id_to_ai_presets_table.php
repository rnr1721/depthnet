<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * compressor_extended_preset_id — optional compressor used when the agent is
 * folded in extended (work) mode. A work stretch wants a work-state recap
 * (goal, established facts with sources, what's read, next step), not the
 * conversational memory the main compressor writes. Null = the main
 * compressor is used in both modes, exactly as before.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('ai_presets', function (Blueprint $table) {
            $table->unsignedBigInteger('compressor_extended_preset_id')
                ->nullable()
                ->after('compressor_preset_id');

            $table->foreign('compressor_extended_preset_id')
                ->references('id')
                ->on('ai_presets')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ai_presets', function (Blueprint $table) {
            $table->dropForeign(['compressor_extended_preset_id']);
            $table->dropColumn('compressor_extended_preset_id');
        });
    }
};
