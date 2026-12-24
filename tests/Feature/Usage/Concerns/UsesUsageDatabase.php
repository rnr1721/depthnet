<?php

namespace Tests\Feature\Usage\Concerns;

use App\Models\AiPreset;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An isolated in-memory sqlite database with a minimal ai_presets and the real
 * usage migrations.
 *
 * The connection is pinned for the same reason as in UsesMemorySandbox: inside
 * the app container DB_CONNECTION=mysql comes from the environment, and these
 * tests must never touch a real database.
 */
trait UsesUsageDatabase
{
    protected function setUpUsageDatabase(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite is not available.');
        }

        config([
            'database.connections.usage_test' => [
                'driver'                  => 'sqlite',
                'database'                => ':memory:',
                'prefix'                  => '',
                'foreign_key_constraints' => true,
            ],
            'database.default' => 'usage_test',
        ]);
        DB::purge('usage_test');
        DB::setDefaultConnection('usage_test');

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->fail('Refusing to run: default connection is not sqlite.');
        }

        Schema::create('ai_presets', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamps();
        });

        foreach (glob(database_path('migrations/2026_12_24_*.php')) as $file) {
            (require $file)->up();
        }
    }

    protected function preset(string $name): AiPreset
    {
        $id = DB::table('ai_presets')->insertGetId(['name' => $name]);

        return AiPreset::findOrFail($id);
    }
}
