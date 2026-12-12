<?php

namespace App\Services\Agent\Plugins\Traits;

use App\Services\Agent\Plugins\DTO\PluginExecutionContext;

/**
 * Default routing for plugin methods.
 */
trait PluginMethodTrait
{
    /**
     * Never exposed as commands, even if the signature matches.
     * A command is a public non-static method (string $content, PluginExecutionContext $context): string.
     */
    private const EXCLUDED_METHODS = [
        // Identity / metadata
        'getName', 'getDescription', 'getInstructions',
        // Lifecycle / dispatch
        'execute', 'hasMethod', 'callMethod', 'getAvailableMethods',
        // Optional hooks
        'registerShortcodes', 'getToolSchema', 'getToolSchemaForContext', 'getInstructionsForContext',
        // UI / formatting
        'getMergeSeparator', 'getSelfClosingTags',
        'getCustomSuccessMessage', 'getCustomErrorMessage',
        'canBeMerged',
        // Config
        'getConfigFields', 'validateConfig', 'getDefaultConfig',
        // Execution metadata side-channel
        'getPluginExecutionMeta',
    ];

    private function isCommandMethod(string $name): bool
    {
        if (in_array($name, self::EXCLUDED_METHODS, true) || str_starts_with($name, '__')
            || !method_exists($this, $name)) {
            return false;
        }
        $m = new \ReflectionMethod($this, $name);
        if (!$m->isPublic() || $m->isStatic()
            || $m->getNumberOfParameters() < 2
            || $m->getNumberOfRequiredParameters() > 2) {
            return false;
        }
        $type = $m->getParameters()[1]->getType();
        return $type instanceof \ReflectionNamedType
            && $type->getName() === PluginExecutionContext::class;
    }

    public function hasMethod(string $method): bool
    {
        return $this->isCommandMethod($this->kebabToCamel($method)) || $this->isCommandMethod($method);
    }

    public function callMethod(string $method, string $content, PluginExecutionContext $context): string
    {
        foreach ([$this->kebabToCamel($method), $method] as $name) {
            if ($this->isCommandMethod($name)) {
                return $this->{$name}($content, $context);
            }
        }
        throw new \BadMethodCallException("Method '{$method}' does not exist in " . static::class);
    }

    public function getAvailableMethods(): array
    {
        return array_values(array_filter(
            get_class_methods($this),
            fn ($m) => $this->isCommandMethod($m),
        ));
    }

    private function kebabToCamel(string $input): string
    {
        return lcfirst(str_replace('-', '', ucwords($input, '-')));
    }

}
