<?php

namespace Tests\Unit\Services\Agent\Skills;

use App\Services\Agent\Skills\SkillMdParser;
use Tests\TestCase;

/**
 * Real SKILL.md files often have an unquoted description with ": " inside.
 * Strict YAML rejects it; the parser repairs top-level scalars and reads it.
 */
class SkillMdColonTest extends TestCase
{
    public function test_unquoted_description_with_colon_is_read(): void
    {
        $raw = "---\nname: terminal\ndescription: Shell work. Use when a task needs a shell: installing software, running scripts.\n"
             . "metadata:\n  depthnet-tools: \"terminal\"\n---\n\nBody text.\n";

        $skill = $this->app->make(SkillMdParser::class)->parse($raw, 'terminal');

        $this->assertSame([], $skill->errors);
        $this->assertStringContainsString('needs a shell: installing', $skill->description);
        $this->assertSame('terminal', $skill->metadata['depthnet-tools'] ?? null);
    }

    public function test_every_bundled_skill_parses(): void
    {
        $parser = $this->app->make(SkillMdParser::class);

        foreach (glob(resource_path('skills/*/SKILL.md')) as $file) {
            $skill = $parser->parseFile($file);
            $this->assertSame([], $skill->errors, basename(dirname($file)) . ': ' . implode('; ', $skill->errors));
        }
    }
}
