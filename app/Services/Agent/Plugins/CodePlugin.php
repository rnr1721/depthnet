<?php

namespace App\Services\Agent\Plugins;

use App\Contracts\Agent\Code\CodeServiceInterface;
use App\Contracts\Agent\Code\LspServiceInterface;
use App\Contracts\Agent\CommandPluginInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\PresetSandboxServiceInterface;
use App\Services\Agent\Code\DTO\EditResult;
use App\Services\Agent\Code\EditRequestParser;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\Traits\PluginConfigTrait;
use App\Services\Agent\Plugins\Traits\PluginExecutionMetaTrait;
use App\Services\Agent\Plugins\Traits\PluginMethodTrait;
use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Services\Agent\Code\DTO\LspLocation;
use App\Services\Agent\Plugins\Support\CommandHint;
use Psr\Log\LoggerInterface;

/**
 * CodePlugin
 *
 * Gives the agent structured access to the sandbox filesystem:
 * navigate directory trees, read files (with line ranges or function context),
 * search by text, and apply targeted edits (replace / patch).
 *
 * Intentionally separate from DocumentManagerPlugin:
 *   - documents = uploaded knowledge base, semantic RAG search
 *   - code      = sandbox workspace, structural file operations
 *
 * Requires a sandbox assigned to the preset.
 * All paths are relative to the sandbox home (~/).
 *
 * This class is the DepthNet protocol layer only: instructions, tool schema,
 * parsing the agent's text (EditRequestParser) and formatting answers.
 * Filesystem work lives in CodeServiceInterface, LSP in LspServiceInterface.
 */
class CodePlugin implements CommandPluginInterface
{
    use PluginMethodTrait;
    use PluginConfigTrait;
    use PluginExecutionMetaTrait;

    public function __construct(
        protected PresetSandboxServiceInterface $presetSandboxService,
        protected CodeServiceInterface $codeService,
        protected EditRequestParser $parser,
        protected LspServiceInterface $lspService,
        protected PluginMetadataServiceInterface $pluginMetadata,
        protected LoggerInterface $logger,
        protected ?SandboxManagerInterface $sandboxManager = null,
    ) {
    }

    // -------------------------------------------------------------------------
    // Identity
    // -------------------------------------------------------------------------

    public function getName(): string
    {
        return 'code';
    }

    public function getDescription(array $config = []): string
    {
        return 'Navigate, understand, and edit files in the sandbox workspace. '
            . 'Includes code intelligence (LSP): symbols, references, hover, definition, diagnostics. '
            . 'All paths are relative to sandbox home (~/). '
            . 'Requires a sandbox assigned to the preset.';
    }

    public function getInstructions(array $config = []): array
    {
        $unified = $config['unified_edit'] ?? true;

        $editInstructions = $unified ? [
            // LSP Code Intelligence — first, so models see it
            '── Code Intelligence (LSP) ──────────────────────────────',
            'Understand code faster without reading entire files:',
            '',
            '• List symbols (classes, methods) in a file:',
            '  [code symbols]app/Http/Controllers/ApiKeyController.php[/code]',
            '',
            '• Find everywhere a symbol is used in the project:',
            '  [code references]app/Models/User.php | User[/code]',
            '',
            '• View documentation for a symbol (signature, params):',
            '  [code hover]app/Http/Controllers/ApiKeyController.php | index[/code]',
            '',
            '• Jump to definition of a symbol:',
            '  [code definition]app/Http/Controllers/ApiKeyController.php | ApiKeyController[/code]',
            '',
            '• Check for errors and warnings:',
            '  [code diagnostics]app/Http/Controllers[/code]',
            '',
            'Format: "file | symbol" for references/definition/hover.',
            'LSP auto-starts on first use — no manual start needed.',
            'Tip: Use [code symbols] first to see what is in a file.',
            '',
            '── File Operations ──────────────────────────────────────',
            'Edit file (replace format): [code edit]path: ...' . "\n" . 'search: ...' . "\n" . 'replace: ...[/code]',
            'Edit file (diff format): [code edit]--- a/...' . "\n" . '+++ b/...[/code]',
            'Create or edit file: [code edit]path: ...' . "\n" . 'replace: ...' . "\n" . 'create:true[/code]',
            'Write file: [code write]path: file.php' . "\n" . 'content: <?php ...[/code]',
            'Edit or overwrite file: [code edit]path: file.php' . "\n" . 'replace: full content[/code]',
            '⚠️ INDENTATION: For Python, YAML, or any indentation-sensitive code — copy leading whitespace from search to replace exactly.',
            'Batch edit multiple files: [code batch]' . "\n"
                . '1. path: app/Models/User.php | search: getStatus | replace: fetchStatus | limit: 1' . "\n"
                . '2. path: app/Services/UserService.php | search: getStatus | replace: fetchStatus' . "\n"
                . '3. path: resources/js/components/UserCard.vue | search: getStatus | replace: fetchStatus' . "\n"
                . '[/code]',
        ] : [
            'Replace in file: [code replace]path: ...' . "\n" . 'search: ...' . "\n" . 'replace: ...[/code]',
            'Apply patch: [code patch]--- a/...' . "\n" . '+++ b/...[/code]',
            '⚠️ INDENTATION: For Python, YAML, or any indentation-sensitive code — copy leading whitespace from search to replace exactly.',
        ];

        return array_merge([
            // Navigation
            'Show directory tree: [code tree][/code]',
            'Tree of specific path: [code tree]app/Services[/code]',
            'File/directory info: [code info]app/Services/UserService.php[/code]',

            // Reading
            'Read full file: [code read]app/Services/UserService.php[/code]',
            'Read line range: [code read]app/Services/UserService.php | lines:1-50[/code]',
            'Read around function: [code read]app/Services/UserService.php | around:calculatePrice[/code]',

            // Search
            'Search text in workspace: [code search]calculatePrice[/code]',
            'Search in specific path: [code search]calculatePrice | path:app/Services[/code]',
        ], $editInstructions);
    }

    public function getToolSchema(array $config = []): array
    {
        $editMethods = ($config['unified_edit'] ?? true)
            ? ['edit', 'batch']
            : ['replace', 'patch'];

        return [
            'name'        => 'code',
            'description' => 'Navigate, understand, and edit files in the sandbox workspace. '
                . 'Includes code intelligence: symbols, references, hover, definition, diagnostics. '
                . 'All paths relative to sandbox home (~/). '
                . 'Use "documents" plugin for semantic search over uploaded knowledge files.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'method'  => [
                        'type'        => 'string',
                        'description' => 'Operation to perform',
                        'enum' => array_merge([
                            'tree', 'info', 'read', 'search', 'write',
                            'symbols', 'references', 'definition', 'hover', 'diagnostics',
                        ], $editMethods),
                    ],
                    'content' => [
                        'type'        => 'string',
                        'description' => implode(' ', [
                            'Argument depends on method:',
                            '',
                            '── Navigation & Reading ────────────────────────────',
                            '• tree: optional path (empty = current directory).',
                            '• info: file or directory path.',
                            '• read: "path" or "path | lines:N-M" or "path | around:functionName".',
                            '• search: "query" or "query | path:dir".',
                            '',
                            '── Code Intelligence (LSP) ─────────────────────────',
                            '• symbols: List all symbols in a file. Use to explore unfamiliar code.',
                            '• references: Find all usages across the project. Format: "file | symbol".',
                            '  Use before renaming or refactoring to see impact.',
                            '• definition: Jump to where a symbol is defined. Format: "file | symbol".',
                            '• hover: Show documentation — signature, params, return type. Format: "file | symbol".',
                            '• diagnostics: Check for errors/warnings in a file or directory.',
                            '',
                            '── Editing ─────────────────────────────────────────',
                            '• edit: Key-value replace or unified diff. Auto-detects format.',
                            '  Key-value: "path: ...\nsearch: ...\nreplace: ...\n[limit: 1]".',
                            '  Diff: "--- a/...\n+++ b/...\n@@ ... @@\n- old\n+ new".',
                            '  Supports "create:true" to create file if it does not exist.',
                            '• write: Create or overwrite file. Format: "path: ...\ncontent: ...".',
                            '• batch: Multi-file edits. Numbered list, each line:',
                            '  "path: file.php | search: old | replace: new [| limit: 1] [| create: true]".',
                            '',
                            '⚠️ For indentation-sensitive languages, preserve exact whitespace.',
                        ]),
                    ],
                ],
                'required' => ['method'],
            ],
        ];
    }

    public function getCustomSuccessMessage(): ?string
    {
        return null;
    }

    public function getCustomErrorMessage(): ?string
    {
        return null;
    }

    public function getConfigFields(): array
    {
        return [
            'enabled' => [
                'type'        => 'checkbox',
                'label'       => 'Enable Code Plugin',
                'description' => 'Allow agent to navigate and edit sandbox filesystem',
                'required'    => false,
            ],
            'max_read_lines' => [
                'type'        => 'number',
                'label'       => 'Max lines to read',
                'description' => 'Maximum lines returned by read command (prevents huge outputs)',
                'min'         => 50,
                'max'         => 2000,
                'value'       => 500,
                'required'    => false,
            ],
            'max_tree_depth' => [
                'type'        => 'number',
                'label'       => 'Max tree depth',
                'description' => 'Maximum directory depth for tree command',
                'min'         => 1,
                'max'         => 10,
                'value'       => 4,
                'required'    => false,
            ],
            'around_context_lines' => [
                'type'        => 'number',
                'label'       => 'Around context lines',
                'description' => 'Lines of context above/below function for "around:" read',
                'min'         => 5,
                'max'         => 100,
                'value'       => 20,
                'required'    => false,
            ],
            'unified_edit' => [
                'type'        => 'checkbox',
                'label'       => 'Use unified edit command',
                'description' => 'Expose single "edit" method instead of separate "replace" and "patch". '
                    . 'The agent auto-detects format (key-value or unified diff).',
                'value'       => true,
                'required'    => false,
            ],
        ];
    }

    public function getDefaultConfig(): array
    {
        return [
            'enabled'              => false,
            'max_read_lines'       => 500,
            'max_tree_depth'       => 4,
            'around_context_lines' => 20,
            'unified_edit' => true,
        ];
    }

    public function getMergeSeparator(): ?string
    {
        return "\n";
    }

    public function canBeMerged(): bool
    {
        return false;
    }

    public function collapseOutput(): bool
    {
        return false;
    }

    public function getSelfClosingTags(): array
    {
        return ['tree', 'lsp-start', 'lsp-stop', 'lsp-status'];
    }

    // -------------------------------------------------------------------------
    // Default — proxies to tree
    // -------------------------------------------------------------------------

    public function execute(string $content, PluginExecutionContext $context): string
    {
        return $this->tree($content ?: '.', $context);
    }

    // -------------------------------------------------------------------------
    // Navigation
    // -------------------------------------------------------------------------

    /**
     * [code tree]optional/path[/code]
     */
    public function tree(string $content, PluginExecutionContext $context): string
    {
        return $this->withSandbox($context, function (string $sandboxId, string $user) use ($content, $context) {
            $path  = $this->normalizePath($content ?: '.', $context);
            $depth = (int) $context->get('max_tree_depth', 4);

            return "[Tree: {$path}]\n" . $this->codeService->tree($sandboxId, $user, $path, $depth);
        });
    }

    /**
     * [code info]path/to/file[/code]
     */
    public function info(string $content, PluginExecutionContext $context): string
    {
        return $this->withSandbox($context, function (string $sandboxId, string $user) use ($content, $context) {
            $path = $this->normalizePath($content, $context);
            if (!$path) {
                return 'Error: path required.';
            }

            return "[Info: {$path}]\n" . $this->codeService->info($sandboxId, $user, $path);
        });
    }

    // -------------------------------------------------------------------------
    // Reading
    // -------------------------------------------------------------------------

    /**
     * [code read]path[/code]
     * [code read]path | lines:1-50[/code]
     * [code read]path | around:functionName[/code]
     */
    public function read(string $content, PluginExecutionContext $context): string
    {
        return $this->withSandbox($context, function (string $sandboxId, string $user) use ($content, $context) {
            [$rawPath, $modifier] = $this->splitModifier($content);
            $path = $this->normalizePath($rawPath, $context);

            if (!$path) {
                return 'Error: path required.';
            }

            if ($this->codeService->pathType($sandboxId, $user, $path) !== 'FILE') {
                return "Error: file not found: {$path}";
            }

            $maxLines = (int) $context->get('max_read_lines', 500);

            if ($modifier && str_starts_with($modifier, 'lines:')) {
                [$from, $to] = array_map('intval', explode('-', substr($modifier, 6), 2) + [1 => 0]);
                $from = max(1, $from);
                $to   = $to < $from ? $from + $maxLines - 1 : min($to, $from + $maxLines - 1);

                return "[{$path} lines {$from}-{$to}]\n"
                    . $this->codeService->readLines($sandboxId, $user, $path, $from, $to);
            }

            if ($modifier && str_starts_with($modifier, 'around:')) {
                $symbol = trim(substr($modifier, 7));

                return "[{$path} around:{$symbol}]\n" . $this->codeService->readAround(
                    $sandboxId,
                    $user,
                    $path,
                    $symbol,
                    (int) $context->get('around_context_lines', 20)
                );
            }

            $head   = $this->codeService->readHead($sandboxId, $user, $path, $maxLines);
            $result = "[Read: {$path}]\n" . $head['text'];

            if ($head['total'] > $maxLines) {
                $result .= "\n\n[Truncated: showing {$maxLines} of {$head['total']} lines. Use lines:N-M to read more.]";
            }

            return $result;
        });
    }

    // -------------------------------------------------------------------------
    // Search
    // -------------------------------------------------------------------------

    /**
     * [code search]query[/code]
     * [code search]query | path:app/Services[/code]
     */
    public function search(string $content, PluginExecutionContext $context): string
    {
        return $this->withSandbox($context, function (string $sandboxId, string $user) use ($content, $context) {
            // The query is NOT a path: only split off the modifier, don't normalize it.
            [$query, $modifier] = $this->splitModifier(trim($content));

            if ($query === '') {
                return 'Error: search query required.';
            }

            $searchPath = $this->normalizePath('.', $context);
            if ($modifier && str_starts_with($modifier, 'path:')) {
                $searchPath = $this->normalizePath(trim(substr($modifier, 5)) ?: '.', $context);
            }

            if ($this->codeService->pathType($sandboxId, $user, $searchPath) === 'NO') {
                return "Error: path not found: {$searchPath}";
            }

            return "[Search: \"{$query}\" in {$searchPath}]\n"
                . $this->codeService->search($sandboxId, $user, $query, $searchPath);
        });
    }

    // -------------------------------------------------------------------------
    // LSP — Language Server Protocol
    // -------------------------------------------------------------------------

    /**
     * [code lsp-start][/code]
     */
    public function lspStart(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Code plugin is disabled.';
        }

        $sandboxId = $this->resolvesSandboxId($context);
        if (!$sandboxId) {
            return 'Error: No running sandbox assigned.';
        }

        $result = $this->lspService->start($sandboxId, $this->sandboxUser($context), 10, $this->workspaceRoot($context));

        if ($result->success) {
            $this->pluginMetadata->set($context->preset, 'code', 'lsp_language', $result->language);
            $this->pluginMetadata->set($context->preset, 'code', 'lsp_pid', $result->pid);
        }

        return $result->message;
    }

    /**
     * [code lsp-stop][/code]
     */
    public function lspStop(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Code plugin is disabled.';
        }

        $sandboxId = $this->resolvesSandboxId($context);
        if (!$sandboxId) {
            return 'Error: No running sandbox assigned.';
        }

        $this->lspService->stop($sandboxId, $this->sandboxUser($context), 5);
        $this->pluginMetadata->remove($context->preset, 'code', 'lsp_language');
        $this->pluginMetadata->remove($context->preset, 'code', 'lsp_pid');

        return 'LSP server stopped.';
    }

    /**
     * [code lsp-status][/code]
     */
    public function lspStatus(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Code plugin is disabled.';
        }

        $sandboxId = $this->resolvesSandboxId($context);
        if (!$sandboxId) {
            return 'Error: No running sandbox assigned.';
        }

        $status = $this->lspService->status($sandboxId, $this->sandboxUser($context), 5);

        return $status->running
            ? "LSP server: running (language: {$status->language}, PID: {$status->pid})"
            // lsp-start is not in the tool_calls schema; it isn't needed either —
            // every LSP method auto-starts the server.
            : 'LSP server: not running. It starts automatically on the next '
                . 'symbols / references / definition / hover / diagnostics call.';
    }

    /**
     * [code references]app/Models/User.php | User[/code]
     */
    public function references(string $content, PluginExecutionContext $context): string
    {
        return $this->withLsp($content, $context, function (string $sandboxId, string $user, string $file, string $symbol) {
            $locations = $this->lspService->references($sandboxId, $file, $symbol, $user, 10);

            if (empty($locations)) {
                return "No references found for '{$symbol}'.";
            }

            $lines = ["References to '{$symbol}' (" . count($locations) . " found):"];
            foreach ($locations as $i => $loc) {
                $lines[] = "  [{$i}] {$loc->position()}";
            }

            return implode("\n", $lines);
        });
    }

    /**
     * [code definition]src/main.ts | fetchData[/code]
     */
    public function definition(string $content, PluginExecutionContext $context): string
    {
        return $this->withLsp($content, $context, function (string $sandboxId, string $user, string $file, string $symbol) {
            $location = $this->lspService->definition($sandboxId, $file, $symbol, $user, 10);

            return $location
                ? "Definition of '{$symbol}':\n  → {$location->position()}"
                : "Definition not found for '{$symbol}'.";
        });
    }

    /**
     * [code hover]lib/query.ts | calculatePrice[/code]
     */
    public function hover(string $content, PluginExecutionContext $context): string
    {
        return $this->withLsp($content, $context, function (string $sandboxId, string $user, string $file, string $symbol) {
            return $this->lspService->hover($sandboxId, $file, $symbol, $user, 10) ?: 'No hover information available.';
        });
    }

    /**
     * [code symbols]app/Services[/code]
     */
    public function symbols(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Code plugin is disabled.';
        }

        $sandboxId = $this->resolvesSandboxId($context);
        if (!$sandboxId) {
            return 'Error: No running sandbox assigned.';
        }

        if ($lspError = $this->ensureLspRunning($sandboxId, $context)) {
            return $lspError;
        }

        $path      = $this->normalizePath($content ?: '.', $context);
        $locations = $this->lspService->symbols($sandboxId, $path, $this->sandboxUser($context), 10);

        if (empty($locations)) {
            return "No symbols found in {$path}.";
        }

        // A function's parameters and locals are noise in an outline.
        $locations = array_values(array_filter($locations, fn (LspLocation $l) => !$l->isLocal()));

        if (empty($locations)) {
            return "No symbols found in {$path}.";
        }

        $lines = ["Symbols in {$path}:"];
        foreach ($locations as $i => $loc) {
            $kind = $loc->kindName();
            $name = $loc->context . ($kind !== '' ? " ({$kind})" : '');

            $lines[] = $loc->context !== ''
                ? "  [{$i}] {$name} — {$loc->position()}"
                : "  [{$i}] {$loc->position()}";
        }

        return implode("\n", $lines);
    }

    /**
     * [code diagnostics]app/[/code]
     */
    public function diagnostics(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Code plugin is disabled.';
        }

        $sandboxId = $this->resolvesSandboxId($context);
        if (!$sandboxId) {
            return 'Error: No running sandbox assigned.';
        }

        if ($lspError = $this->ensureLspRunning($sandboxId, $context)) {
            return $lspError;
        }

        $path        = $this->normalizePath($content, $context) ?: '.';
        $diagnostics = $this->lspService->diagnostics($sandboxId, $path, $this->sandboxUser($context), 10);

        if (empty($diagnostics)) {
            return "No diagnostics issues found. ✅";
        }

        $lines = ["Diagnostics for {$path}:"];
        foreach ($diagnostics as $d) {
            $lines[] = "  {$d->icon()} {$d->file}:{$d->line} — {$d->message}";
        }

        return implode("\n", $lines);
    }

    /**
     * Auto-start LSP if not running.
     *
     * Returns null when the LSP is up, otherwise an error for the agent. A
     * failed start used to be swallowed, so every query that followed
     * answered "No symbols found" / "No diagnostics issues found ✅" — an
     * instrument that is down still reporting a clean result.
     */
    private function ensureLspRunning(string $sandboxId, PluginExecutionContext $context): ?string
    {
        $user = $this->sandboxUser($context);

        $root    = rtrim($this->workspaceRoot($context), '/') ?: '/';
        $running = $this->lspService->runningRoot($sandboxId, $user, 5);

        if ($running !== null) {
            // '' — a runner too old to say; keep it rather than restart each call.
            if ($running === '' || rtrim($running, '/') === $root) {
                return null;
            }

            // The workspace root moved (projectmap root): the server indexes
            // one project, so start it over on the new one.
            $this->lspService->stop($sandboxId, $user, 5);
        }

        $result = $this->lspService->start($sandboxId, $user, 10, $root);

        if ($result->success) {
            $this->pluginMetadata->set($context->preset, 'code', 'lsp_language', $result->language);
            return null;
        }

        $reason = trim(preg_replace('/\s+/', ' ', (string) $result->message)) ?: 'unknown reason';

        return "Error: LSP is not running, so no symbols/definitions/diagnostics are available — {$reason} "
            . '(workspace root: ' . $this->workspaceRoot($context) . '). '
            . 'The LSP needs a project marker in the root (e.g. pyproject.toml or requirements.txt for Python, '
            . 'package.json, go.mod, composer.json…) and its language server installed. '
            . 'Plain text search still works: ' . CommandHint::method($context->preset, $this->getName(), 'search', 'text') . '.';
    }

    /**
     * Shared prelude for "file | symbol" LSP methods.
     *
     * @param callable(string, string, string, string): string $fn
     */
    private function withLsp(string $content, PluginExecutionContext $context, callable $fn): string
    {
        if (!$context->enabled) {
            return 'Error: Code plugin is disabled.';
        }

        $sandboxId = $this->resolvesSandboxId($context);
        if (!$sandboxId) {
            return 'Error: No running sandbox assigned.';
        }

        if ($lspError = $this->ensureLspRunning($sandboxId, $context)) {
            return $lspError;
        }

        [$file, $symbol] = $this->splitModifier($content);
        $file   = $this->normalizePath($file, $context);
        $symbol = $this->normalizeSymbol($symbol);

        if (!$file || !$symbol) {
            return 'Error: Format: "file | symbol".';
        }

        return $fn($sandboxId, $this->sandboxUser($context), $file, $symbol);
    }

    // -------------------------------------------------------------------------
    // Editing
    // -------------------------------------------------------------------------

    /**
     * [code replace]
     * path: app/Services/UserService.php
     * search: return $total;
     * replace: return round($total, 2);
     * [/code]
     */
    public function replace(string $content, PluginExecutionContext $context): string
    {
        return $this->withSandbox($context, function (string $sandboxId, string $user) use ($content, $context) {
            $params = $this->parser->parseKeyValue($content);
            $path   = $this->normalizePath($params['path'] ?? '', $context);

            if (!$path || !array_key_exists('replace', $params)) {
                return 'Error: replace requires at least path and replace fields.';
            }

            return $this->codeService->replaceInFile(
                $sandboxId,
                $user,
                $path,
                ($params['search'] ?? '') === '' ? null : $params['search'],
                $params['replace'],
                isset($params['limit']) ? (int) $params['limit'] : null,
                filter_var($params['create'] ?? false, FILTER_VALIDATE_BOOLEAN),
            )->toText();
        });
    }

    /**
     * [code patch]
     * --- a/path/to/file.php
     * +++ b/path/to/file.php
     * @@ -10,7 +10,7 @@
     * -    return $total;
     * +    return round($total, 2);
     * [/code]
     */
    public function patch(string $content, PluginExecutionContext $context): string
    {
        return $this->withSandbox($context, function (string $sandboxId, string $user) use ($content) {
            if (trim($content) === '') {
                return 'Error: patch content is empty.';
            }

            return $this->codeService->applyPatch($sandboxId, $user, $content)->toText();
        });
    }

    public function edit(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Code plugin is disabled.';
        }

        $trimmed = trim($content);

        if ($this->parser->isUnifiedDiff($trimmed)) {
            return $this->patch($trimmed, $context);
        }

        $params = $this->parser->parseKeyValue($trimmed);

        if (isset($params['path']) && array_key_exists('replace', $params)) {
            return $this->replace($trimmed, $context);
        }

        if ($this->parser->looksLikeDiff($trimmed)) {
            return $this->patch($trimmed, $context);
        }

        return "Error: Could not parse edit content. Expected \"path: ...\\nsearch: ...\\nreplace: ...\" "
            . 'or a unified diff (--- a/..., +++ b/..., @@ ... @@).';
    }

    public function write(string $content, PluginExecutionContext $context): string
    {
        return $this->withSandbox($context, function (string $sandboxId, string $user) use ($content, $context) {
            $params = $this->parser->parseKeyValue($content);
            $path   = $this->normalizePath($params['path'] ?? '', $context);
            $data   = $params['content'] ?? $params['text'] ?? $params['code'] ?? $params['data'] ?? null;

            if (!$path || $data === null) {
                return 'Error: write requires path and content.';
            }

            $result = $this->codeService->writeFile($sandboxId, $user, $path, $data);

            return $result->isSuccess() ? "Written: {$path}" : $result->toText();
        });
    }

    /**
     * [code batch]
     * 1. path: app/Models/User.php | search: getStatus | replace: fetchStatus | limit: 1
     * 2. path: app/Services/UserService.php | search: getStatus | replace: fetchStatus
     * 3. path: resources/js/components/UserCard.vue | search: getStatus | replace: fetchStatus
     * [/code batch]
     *
     * Or in tool_calls mode:
     * {method: "batch", content: "1. path:...\n2. path:..."}
     */
    public function batch(string $content, PluginExecutionContext $context): string
    {
        return $this->withSandbox($context, function (string $sandboxId, string $user) use ($content, $context) {
            $operations = $this->parser->parseBatch($content);

            if (empty($operations)) {
                return "Error: No valid operations found. Format:\n"
                     . "1. path: file.php | search: old | replace: new\n"
                     . "2. path: file2.php | search: old | replace: new";
            }

            $results    = [];
            $hasErrors  = false;
            $totalFiles = count($operations);

            foreach ($operations as $op) {
                $path  = $this->normalizePath($op['path'], $context);
                $label = "[{$op['index']}/{$totalFiles}] {$path}";

                try {
                    $result = $this->codeService->replaceInFile(
                        $sandboxId,
                        $user,
                        $path,
                        $op['search'],
                        $op['replace'],
                        $op['limit'] ?? null,
                        $op['create'] ?? false,
                    );
                } catch (\Throwable $e) {
                    $results[] = "{$label} — ERROR: {$e->getMessage()}";
                    $hasErrors = true;
                    continue;
                }

                $results[] = match ($result->status) {
                    EditResult::UPDATED   => "{$label} — OK",
                    EditResult::CREATED   => "{$label} — CREATED",
                    EditResult::NO_CHANGE => "{$label} — NO CHANGE",
                    default               => "{$label} — FAILED: {$result->toText()}",
                };

                if (!$result->isSuccess() && $result->status !== EditResult::NO_CHANGE) {
                    $hasErrors = true;
                }
            }

            $summary = $hasErrors
                ? "Batch completed with errors ({$totalFiles} files processed):"
                : "Batch completed successfully ({$totalFiles} files):";

            return $summary . "\n" . implode("\n", $results);
        });
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Common prelude: plugin enabled + running sandbox.
     *
     * @param callable(string, string): string $fn  receives (sandboxId, user)
     */
    private function withSandbox(PluginExecutionContext $context, callable $fn): string
    {
        if (!$context->enabled) {
            return 'Error: Code plugin is disabled.';
        }

        $sandboxId = $this->resolvesSandboxId($context);
        if (!$sandboxId) {
            return 'Error: no sandbox assigned to this preset or sandbox is not running.';
        }

        try {
            return $fn($sandboxId, $this->sandboxUser($context));
        } catch (\Throwable $e) {
            $this->logger->error('CodePlugin error', [
                'preset_id' => $context->preset->id,
                'error'     => $e->getMessage(),
            ]);

            return 'Error: ' . $e->getMessage();
        }
    }

    private function sandboxUser(PluginExecutionContext $context): string
    {
        return (string) $context->get('user', 'sandbox-user');
    }

    private function workspaceRoot(PluginExecutionContext $context): string
    {
        $root = $this->pluginMetadata->get($context->preset, 'projectmap', 'workspace_root');

        return is_string($root) && $root !== '' ? $root : $this->sandboxHome($context);
    }

    /**
     * Home of the preset's sandbox as its backend reports it; the Docker
     * default when nothing is assigned or the backend can't say.
     */
    /**
     * Home per preset, briefly cached: a command may normalize several paths,
     * and the plugin instance can outlive a sandbox reassignment in a worker.
     *
     * @var array<int, array{home: string, at: int}>
     */
    private array $homeCache = [];

    private function sandboxHome(PluginExecutionContext $context): string
    {
        $id     = (int) $context->preset->id;
        $cached = $this->homeCache[$id] ?? null;

        if ($cached === null || time() - $cached['at'] > 60) {
            $cached = $this->homeCache[$id] = ['home' => $this->lookupSandboxHome($context), 'at' => time()];
        }

        return $cached['home'];
    }

    private function lookupSandboxHome(PluginExecutionContext $context): string
    {
        $sandboxId = $this->resolvesSandboxId($context);
        if ($sandboxId === null || $this->sandboxManager === null) {
            return '/home/sandbox-user';
        }

        try {
            return rtrim($this->sandboxManager->getHomeDirectory($sandboxId), '/') ?: '/home/sandbox-user';
        } catch (\Throwable) {
            return '/home/sandbox-user';
        }
    }

    /**
     * Resolve sandbox ID from preset assignment.
     */
    private function resolvesSandboxId(PluginExecutionContext $context): ?string
    {
        $assignment = $this->presetSandboxService->getAssignedSandbox($context->preset->id);

        if (!$assignment || $assignment['sandbox']->status !== 'running') {
            return null;
        }

        return $assignment['sandbox_id'];
    }

    /**
     * Split "path | modifier" into [path, modifier|null].
     *
     * @return array{string, string|null}
     */
    private function splitModifier(string $content): array
    {
        if (str_contains($content, ' | ')) {
            [$path, $modifier] = explode(' | ', $content, 2);
            return [trim($path), trim($modifier)];
        }
        return [trim($content), null];
    }

    /**
     * Strip "key: " prefix and expand ~ to the sandbox home.
     * Safe to call on any model-provided path input.
     */
    private function normalizePath(?string $input, PluginExecutionContext $context): string
    {
        $input = trim((string) $input);

        // 1. Strip model noise like "path: /path" (only safe prefixes, not arbitrary ":")
        if (preg_match('/^[a-zA-Z_]+:\s+/', $input)) {
            $input = trim(preg_replace('/^[a-zA-Z_]+:\s+/', '', $input));
        }

        if ($input === '') {
            return $input;
        }

        // "." is the workspace root, the same place relative paths resolve
        // from, so `tree .` and `symbols calculator.py` agree on where they are.
        if ($input === '.') {
            $root = $this->pluginMetadata->get($context->preset, 'projectmap', 'workspace_root');

            return is_string($root) && $root !== '' ? $this->normalizeAbsolutePath($root) : $input;
        }

        // 2. Expand ~
        if ($input === '~') {
            $input = $this->sandboxHome($context);
        } elseif (str_starts_with($input, '~/')) {
            $input = $this->sandboxHome($context) . '/' . substr($input, 2);
        }

        // 3. Resolve relative paths using workspace root (if available)
        if (!str_starts_with($input, '/')) {
            $root = $this->pluginMetadata->get($context->preset, 'projectmap', 'workspace_root');

            if (is_string($root) && $root !== '') {
                $input = rtrim($this->normalizeAbsolutePath($root), '/') . '/' . $input;
            }
        }

        // 4. Normalize absolute/merged path safely
        return $this->normalizeAbsolutePath($input);
    }

    private function normalizeAbsolutePath(string $path): string
    {
        $path       = str_replace('\\', '/', $path);
        $isAbsolute = str_starts_with($path, '/');
        $stack      = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if (!empty($stack)) {
                    array_pop($stack);
                }
                continue;
            }

            $stack[] = $part;
        }

        $normalized = implode('/', $stack);

        if ($isAbsolute) {
            $normalized = '/' . $normalized;
        }

        return $normalized === '' ? ($isAbsolute ? '/' : '') : $normalized;
    }

    /**
     * Strip "symbol: " or other key: prefix from a symbol name.
     * Model may pass "symbol: index" instead of just "index".
     */
    private function normalizeSymbol(?string $symbol): ?string
    {
        if ($symbol === null || $symbol === '') {
            return $symbol;
        }

        if (str_contains($symbol, ': ')) {
            $symbol = trim(substr($symbol, strpos($symbol, ': ') + 2));
        }

        return $symbol;
    }

    /**
     * Filesystem navigation state lives outside the model; needs continuity.
     */
    public function needsLongContext(): bool
    {
        return true;
    }
}
