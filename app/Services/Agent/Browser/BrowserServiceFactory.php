<?php

namespace App\Services\Agent\Browser;

use App\Contracts\Agent\Browser\BrowserServiceInterface;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;

/**
 * Builds a BrowserService configured from a preset's execution context.
 *
 * The plugin is a stateless singleton — it can't hold a preset-specific
 * service URL or timeout. This factory reads those from the runtime context
 * and hands back a ready transport, keeping the plugin free of HTTP details
 * and free of per-preset state.
 */
class BrowserServiceFactory
{
    public function __construct(
        protected HttpFactory $http,
        protected LoggerInterface $logger,
    ) {
    }

    public function fromContext(PluginExecutionContext $context): BrowserServiceInterface
    {
        $url = $context->get(
            'service_url',
            env('BROWSER_SERVICE_URL', 'http://browser-service:3001')
        );

        $timeout = (int) $context->get('request_timeout', 60);

        $policy = [
            'allowedDomains' => DomainList::parse((string) $context->get('allowed_domains', '')),
            'blockedDomains' => DomainList::parse((string) $context->get('blocked_domains', '')),
        ];

        $options = array_filter([
            'textLimit'  => (int) $context->get('text_limit', 0) ?: null,
            'linksLimit' => (int) $context->get('links_limit', 0) ?: null,
            'autoShot'   => $context->get('vision_mode', 'on_demand') === 'auto' ? true : null,
            'allowEval'  => $context->get('allow_eval', false) ? true : null,
            'locale'     => trim((string) $context->get('locale', '')) ?: null,
            'timezone'   => trim((string) $context->get('timezone', '')) ?: null,
        ]);

        return new BrowserService($this->http, $this->logger, $url, $timeout, $policy, $options);
    }
}
