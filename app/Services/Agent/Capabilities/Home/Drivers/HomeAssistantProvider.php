<?php

namespace App\Services\Agent\Capabilities\Home\Drivers;

use App\Contracts\Agent\Capabilities\HomeProviderInterface;
use App\Services\Agent\Capabilities\Home\DTO\CameraFrame;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\HomeInfo;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\HomeException;
use App\Services\Agent\Capabilities\Home\Traits\ProvidesHomeFields;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Home Assistant over its REST API.
 *
 *   GET  /api/config                     ping
 *   GET  /api/states                     all states
 *   GET  /api/history/period/<start>     recorder history
 *   GET  /api/camera_proxy/<entity>      a camera frame
 *   POST /api/services/<domain>/<svc>    a service call
 *
 * Use a token of a dedicated non-admin HA user: this driver only reads and
 * presses buttons, and the token lives in the DepthNet database.
 */
class HomeAssistantProvider implements HomeProviderInterface
{
    use ProvidesHomeFields;

    public const DRIVER = 'home_assistant';

    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;

    protected string $baseUrl;
    protected string $token;
    protected int $timeout;

    /** @param array<string, mixed> $config */
    public function __construct(
        protected HttpFactory $http,
        protected ClockInterface $clock,
        protected LoggerInterface $logger,
        protected array $config = [],
    ) {
        $this->baseUrl = rtrim(trim((string) ($config['ha_url'] ?? '')), '/');
        $this->token   = trim((string) ($config['token'] ?? ''));
        $this->timeout = max(3, min(60, (int) ($config['timeout'] ?? 15)));
    }

    // ── CapabilityProviderInterface ──────────────────────────────────────────

    public function getDriverName(): string
    {
        return self::DRIVER;
    }

    public function getDisplayName(): string
    {
        return 'Home Assistant';
    }

    public function getConfigFields(): array
    {
        return array_merge([
            'ha_url' => [
                'type'        => 'url',
                'label'       => 'Home Assistant URL',
                'description' => 'As reachable FROM the DepthNet containers (app and queue), e.g. http://192.168.0.10:8123.',
                'placeholder' => 'http://host.docker.internal:8123',
                'required'    => true,
            ],
            'token' => [
                'type'        => 'password',
                'label'       => 'Long-lived access token',
                'description' => 'HA profile → Security → Long-lived access tokens. Best from a dedicated non-admin user. '
                    . 'Never shown to the agent.',
                'required'    => true,
            ],
            'timeout' => [
                'type'        => 'number',
                'label'       => 'Request timeout (seconds)',
                'min'         => 3,
                'max'         => 60,
                'required'    => false,
            ],
        ], $this->homeFields());
    }

    public function getDefaultConfig(): array
    {
        return array_merge([
            'ha_url'  => 'http://host.docker.internal:8123',
            'token'   => '',
            'timeout' => 15,
        ], $this->homeDefaults());
    }

    public function validateConfig(array $config): array
    {
        $errors = [];

        $url = trim((string) ($config['ha_url'] ?? ''));
        if ($url === '') {
            $errors['ha_url'] = 'Home Assistant URL is required.';
        } elseif (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $errors['ha_url'] = 'Must be an http(s) URL.';
        }

        // The page sends the mask back for an unchanged password; the
        // controller swaps it for the stored token before saving.
        if (trim((string) ($config['token'] ?? '')) === '') {
            $errors['token'] = 'Access token is required.';
        }

        return $errors + $this->validateHomeFields($config);
    }

    // ── HomeProviderInterface ────────────────────────────────────────────────

    public function settings(): HomeSettings
    {
        return $this->homeSettings($this->config);
    }

    /** The base URL — the same key the local HomePlugin used, so its memory carries over. */
    public function hubKey(): string
    {
        return $this->baseUrl;
    }

    public function ping(): HomeInfo
    {
        $data = $this->json($this->get('/api/config'));

        return new HomeInfo(
            version:      (string) ($data['version'] ?? '?'),
            locationName: isset($data['location_name']) ? (string) $data['location_name'] : null,
            components:   array_values(array_filter((array) ($data['components'] ?? []), 'is_string')),
        );
    }

    public function states(): array
    {
        $out = [];
        foreach ($this->json($this->get('/api/states')) as $row) {
            if (is_array($row) && isset($row['entity_id'])) {
                $state = $this->toState($row, (string) $row['entity_id']);
                $out[$state->entityId] = $state;
            }
        }

        return $out;
    }

    public function history(array $entityIds, \DateTimeInterface $start, \DateTimeInterface $end): array
    {
        $entityIds = array_values(array_unique(array_filter($entityIds)));
        if ($entityIds === []) {
            return [];
        }

        $response = $this->get('/api/history/period/' . rawurlencode($this->iso($start)), [
            'filter_entity_id'         => implode(',', $entityIds),
            'end_time'                 => $this->iso($end),
            // Later rows carry only state + last_changed; the first is full.
            'minimal_response'         => '',
            'significant_changes_only' => '0',
        ], notFound: 'history is not available (is the recorder integration enabled?)');

        $out = [];
        foreach ($this->json($response) as $list) {
            if (!is_array($list) || !isset($list[0]['entity_id'])) {
                continue;
            }
            $id   = (string) $list[0]['entity_id'];
            $rows = [];
            foreach ($list as $row) {
                if (is_array($row)) {
                    $rows[] = $this->toState($row, $id);
                }
            }
            $out[$id] = $rows;
        }

        return $out;
    }

    public function cameraImage(string $entityId): CameraFrame
    {
        $response = $this->get('/api/camera_proxy/' . $entityId, notFound: "camera {$entityId} not found");

        $mime  = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0])) ?: 'image/jpeg';
        $bytes = $response->body();

        if (!str_starts_with($mime, 'image/') || $bytes === '') {
            throw new HomeException(HomeException::BAD_RESPONSE, "camera {$entityId} did not return an image");
        }
        if (strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new HomeException(HomeException::BAD_RESPONSE, "camera {$entityId} returned an image over 10 MB");
        }

        return new CameraFrame($bytes, $mime, \DateTimeImmutable::createFromInterface($this->clock->now()));
    }

    public function callService(string $domain, string $service, array $data): void
    {
        if (!preg_match('/^[a-z_]+$/', $domain) || !preg_match('/^[a-z_]+$/', $service)) {
            throw new HomeException(HomeException::BAD_RESPONSE, "invalid service {$domain}.{$service}");
        }

        $this->send(
            fn (PendingRequest $r) => $r->acceptJson()->post($this->url("/api/services/{$domain}/{$service}"), $data),
            "{$domain}.{$service}",
            notFound: "service {$domain}.{$service} not found",
        );
    }

    // ── HTTP ─────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $query */
    protected function get(string $path, array $query = [], ?string $notFound = null): Response
    {
        return $this->send(
            fn (PendingRequest $r) => $r->acceptJson()->get($this->url($path), $query),
            $path,
            $notFound,
        );
    }

    /**
     * @param callable(PendingRequest): Response $call
     */
    protected function send(callable $call, string $what, ?string $notFound = null): Response
    {
        if ($this->baseUrl === '' || $this->token === '') {
            throw new HomeException(HomeException::NOT_CONFIGURED, 'Home Assistant URL or token is not set');
        }

        try {
            $response = $call($this->http->withToken($this->token)->timeout($this->timeout));
        } catch (\Throwable $e) {
            $message = $this->scrub($e->getMessage());
            $this->logger->warning("HomeAssistantProvider: {$what} failed — {$message}");
            throw new HomeException(HomeException::UNREACHABLE, 'Home Assistant is unreachable: ' . $message, null, $e);
        }

        if ($response->successful()) {
            return $response;
        }

        $status = $response->status();
        [$reason, $message] = match (true) {
            $status === 401, $status === 403 => [HomeException::AUTH, 'Home Assistant rejected the token'],
            $status === 404                  => [HomeException::NOT_FOUND, $notFound ?? 'not found'],
            default                          => [HomeException::HTTP, 'Home Assistant answered HTTP ' . $status
                . $this->bodyHint($response)],
        };

        $this->logger->warning("HomeAssistantProvider: {$what} → HTTP {$status}");

        throw new HomeException($reason, $message, $status);
    }

    protected function url(string $path): string
    {
        return $this->baseUrl . $path;
    }

    /** @return array<mixed> */
    protected function json(Response $response): array
    {
        $data = $response->json();
        if (!is_array($data)) {
            throw new HomeException(HomeException::BAD_RESPONSE, 'Home Assistant answered with something that is not JSON');
        }

        return $data;
    }

    private function bodyHint(Response $response): string
    {
        $body = trim(mb_substr(strip_tags((string) $response->body()), 0, 200));

        return $body !== '' ? ': ' . $this->scrub($body) : '';
    }

    /**
     * Keep the hub address out of anything the agent may read: Guzzle appends
     * "for <url>" and cURL hints to its messages.
     */
    protected function scrub(string $message): string
    {
        $message = (string) preg_replace('#\s*\(see https?://curl\.haxx\.se[^)]*\)#', '', $message);
        $message = (string) preg_replace('#\s+for https?://\S+#', '', $message);

        if ($this->baseUrl !== '') {
            $message = str_replace($this->baseUrl, 'Home Assistant', $message);
            $host = (string) parse_url($this->baseUrl, PHP_URL_HOST);
            if ($host !== '') {
                $message = str_replace($host, 'Home Assistant', $message);
            }
        }
        if ($this->token !== '') {
            $message = str_replace($this->token, '***', $message);
        }

        return trim($message);
    }

    // ── Mapping ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $row */
    protected function toState(array $row, string $entityId): EntityState
    {
        return new EntityState(
            entityId:     $entityId,
            state:        (string) ($row['state'] ?? ''),
            attributes:   is_array($row['attributes'] ?? null) ? $row['attributes'] : [],
            lastChanged:  $this->time($row['last_changed'] ?? null),
            lastUpdated:  $this->time($row['last_updated'] ?? null),
            lastReported: $this->time($row['last_reported'] ?? null),
        );
    }

    protected function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    protected function iso(\DateTimeInterface $t): string
    {
        return \DateTimeImmutable::createFromInterface($t)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
    }
}
