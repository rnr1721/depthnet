<?php

namespace Tests\Unit\Services\Agent\Code;

use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Services\Agent\Code\LspService;
use App\Services\Sandbox\DTO\ExecutionResult;
use Mockery;
use Tests\TestCase;

/**
 * documentSymbol points at the start of a declaration (`def`, `class`), and a
 * position request on that keyword answers nothing. The request has to land
 * on the name — and a name the file only imports has to be found by text.
 */
class SymbolPositionTest extends TestCase
{
    /** @var array<int, array<string, mixed>> requests sent to the runner */
    private array $requests = [];

    private const CALC = [
        1 => '"""A tiny calculator module."""',
        4 => 'def add(a: int, b: int) -> int:',
        14 => 'class Calculator:',
        20 => '    def accumulate(self, value: int) -> int:',
    ];

    private function lsp(): LspService
    {
        $symbols = json_encode(['results' => [
            ['file' => '/w/calculator.py', 'line' => 4, 'col' => 1, 'context' => 'add'],
            ['file' => '/w/calculator.py', 'line' => 14, 'col' => 1, 'context' => 'Calculator'],
            ['file' => '/w/calculator.py', 'line' => 20, 'col' => 5, 'context' => 'accumulate'],
        ]]);

        $m = Mockery::mock(SandboxManagerInterface::class);
        $m->shouldReceive('getHomeDirectory')->andReturn('/w');
        $m->shouldReceive('executeCommand')->andReturnUsing(function ($id, $cmd) use ($symbols) {
            $out = '';
            if (str_starts_with($cmd, 'command -v')) {
                $out = '/usr/local/bin/lsp-runner';
            } elseif (preg_match("/^echo '(.*)' \\| .* request/s", $cmd, $r)) {
                $req = json_decode($r[1], true);
                $this->requests[] = $req;
                $out = match ($req['method']) {
                    'symbols' => str_contains($req['file'], 'calculator') ? $symbols : '{"results": []}',
                    'definition' => '{"results": [{"file": "/w/calculator.py", "line": 4, "col": 5}]}',
                    default => '{"hover": "def add(a: int, b: int) -> int"}',
                };
            } elseif (preg_match("/^sed -n '(\\d+)p'/", $cmd, $l)) {
                $out = '|' . (self::CALC[(int) $l[1]] ?? '');
            } elseif (str_starts_with($cmd, 'grep -n -m1 -w -F')) {
                $out = "1:from calculator import Calculator, add, multiply";
            }

            return new ExecutionResult(output: $out, error: '', exitCode: 0, executionTime: 0.0);
        });

        return new LspService($m, $this->app->make('log'));
    }

    private function lastPosition(): array
    {
        $r = end($this->requests);

        return [$r['line'], $r['character']];
    }

    public function test_hover_on_a_function_lands_on_its_name_not_on_def(): void
    {
        $lsp = $this->lsp();

        $this->assertNotSame('', $lsp->hover('s', '/w/calculator.py', 'add', 'u', 5));
        $this->assertSame([4, 5], $this->lastPosition());
    }

    public function test_class_and_indented_method_names(): void
    {
        $lsp = $this->lsp();

        $lsp->hover('s', '/w/calculator.py', 'Calculator', 'u', 5);
        $this->assertSame([14, 7], $this->lastPosition());

        $lsp->hover('s', '/w/calculator.py', 'accumulate', 'u', 5);
        $this->assertSame([20, 9], $this->lastPosition());
    }

    public function test_an_imported_name_is_found_by_text(): void
    {
        $lsp = $this->lsp();

        $loc = $lsp->definition('s', '/w/main.py', 'add', 'u', 5);

        $this->assertNotNull($loc);
        $this->assertSame('/w/calculator.py', $loc->file);
        $this->assertSame([1, 36], $this->lastPosition());
    }

    public function test_word_column_matches_whole_identifiers_only(): void
    {
        $this->assertSame(8, LspService::wordColumn('result=add(1)', 'add'));
        $this->assertNull(LspService::wordColumn('padding = 1', 'add'));
        $this->assertSame(14, LspService::wordColumn('add = 1; x = add', 'add', 2));
        $this->assertSame(4, LspService::wordColumn('ім add', 'add'));
    }
}
