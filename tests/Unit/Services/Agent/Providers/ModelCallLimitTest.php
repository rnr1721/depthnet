<?php

namespace Tests\Unit\Services\Agent\Providers;

use App\Services\Agent\Providers\Support\ModelCallLimit;
use App\Services\Agent\Providers\Traits\RetriesTransientErrors;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Tests\TestCase;

/**
 * A scoped budget caps the provider's own long timeout and drops retries,
 * only inside within(), and is restored afterwards even on exceptions.
 */
class ModelCallLimitTest extends TestCase
{
    private function provider(): object
    {
        return new class {
            use RetriesTransientErrors;

            public function prepare(PendingRequest $r): PendingRequest
            {
                return $this->withTransientRetry($r);
            }
        };
    }

    private function request(): PendingRequest
    {
        return $this->app->make(HttpFactory::class)->timeout(120);
    }

    public function test_budget_caps_timeout_inside_scope_only(): void
    {
        config(['ai.global.retry.delays_ms' => [2000, 5000]]);
        $provider = $this->provider();

        $inside = ModelCallLimit::within(30, fn () => $provider->prepare($this->request()));
        $this->assertSame(30, $inside->getOptions()['timeout']);
        $this->assertSame(10, $inside->getOptions()['connect_timeout']);

        $outside = $provider->prepare($this->request());
        $this->assertSame(120, $outside->getOptions()['timeout']);
        $this->assertNull(ModelCallLimit::current());
    }

    public function test_budget_is_restored_after_an_exception(): void
    {
        try {
            ModelCallLimit::within(5, fn () => throw new \RuntimeException('boom'));
        } catch (\RuntimeException) {
        }

        $this->assertNull(ModelCallLimit::current());
    }
}
