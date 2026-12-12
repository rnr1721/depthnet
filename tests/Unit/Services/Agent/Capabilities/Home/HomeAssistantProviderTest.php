<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Services\Agent\Capabilities\Home\Drivers\HomeAssistantProvider;
use App\Services\Agent\Capabilities\Home\HomeException;
use Carbon\CarbonImmutable;
use Carbon\FactoryImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The REST transport against a faked HTTP client. No network.
 */
class HomeAssistantProviderTest extends TestCase
{
    private const URL   = 'http://10.0.0.5:8123';
    private const TOKEN = 'secret-token-123';

    private HttpFactory $http;

    protected function setUp(): void
    {
        $this->http = new HttpFactory();
        CarbonImmutable::setTestNow('2026-12-12 10:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
    }

    public function test_ping_reads_version_and_components_with_bearer_token(): void
    {
        $this->http->fake([self::URL . '/api/config' => $this->http->response([
            'version' => '2026.11.2', 'location_name' => 'Home', 'components' => ['recorder', 'camera'],
        ])]);

        $info = $this->provider()->ping();

        $this->assertSame('2026.11.2', $info->version);
        $this->assertSame('Home', $info->locationName);
        $this->assertTrue($info->has('recorder'));
        $this->http->assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer ' . self::TOKEN));
    }

    public function test_states_are_keyed_by_entity_with_all_three_times(): void
    {
        $this->http->fake([self::URL . '/api/states' => $this->http->response([[
            'entity_id'     => 'sensor.t1',
            'state'         => '21.5',
            'attributes'    => ['unit_of_measurement' => '°C', 'device_class' => 'temperature'],
            'last_changed'  => '2026-12-12T08:00:00+00:00',
            'last_updated'  => '2026-12-12T09:00:00+00:00',
            'last_reported' => '2026-12-12T09:55:00+00:00',
        ], [
            'entity_id' => 'binary_sensor.door', 'state' => 'unavailable',
        ]])]);

        $states = $this->provider()->states();

        $this->assertSame(['sensor.t1', 'binary_sensor.door'], array_keys($states));
        $t = $states['sensor.t1'];
        $this->assertSame(21.5, $t->numeric());
        $this->assertSame('°C', $t->unit());
        $this->assertSame('temperature', $t->deviceClass());
        $this->assertSame('2026-12-12T09:55:00+00:00', $t->lastSeen()->format(DATE_ATOM));
        $this->assertTrue($states['binary_sensor.door']->isUnknown());
        $this->assertNull($states['binary_sensor.door']->lastSeen());
    }

    public function test_history_query_and_minimal_rows(): void
    {
        $this->http->fake([self::URL . '/api/history/period/*' => $this->http->response([[
            ['entity_id' => 'sensor.t1', 'state' => '20', 'attributes' => ['unit_of_measurement' => '°C'],
             'last_changed' => '2026-12-12T08:00:00+00:00'],
            ['state' => '21', 'last_changed' => '2026-12-12T09:00:00+00:00'],
        ]])]);

        $start = new \DateTimeImmutable('2026-12-12T12:00:00+02:00');
        $end   = new \DateTimeImmutable('2026-12-12T13:00:00+02:00');
        $rows  = $this->provider()->history(['sensor.t1', 'sensor.t1'], $start, $end);

        $this->assertCount(2, $rows['sensor.t1']);
        $this->assertSame('sensor.t1', $rows['sensor.t1'][1]->entityId, 'minimal rows inherit the entity id');
        $this->assertSame('21', $rows['sensor.t1'][1]->state);

        $this->http->assertSent(function (Request $r) {
            return str_contains($r->url(), '/api/history/period/2026-12-12T10%3A00%3A00%2B00%3A00')
                && $r['filter_entity_id'] === 'sensor.t1'
                && $r['end_time'] === '2026-12-12T11:00:00+00:00'
                && $r['significant_changes_only'] === '0';
        });
    }

    public function test_history_404_says_recorder(): void
    {
        $this->http->fake([self::URL . '/*' => $this->http->response('', 404)]);

        $e = $this->catch(fn () => $this->provider()->history(['sensor.t1'], new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable()));

        $this->assertSame(HomeException::NOT_FOUND, $e->reason);
        $this->assertStringContainsString('recorder', $e->getMessage());
    }

    public function test_camera_frame_carries_mime_and_fetch_time(): void
    {
        $this->http->fake([self::URL . '/api/camera_proxy/camera.x' => $this->http->response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg; charset=x'])]);

        $frame = $this->provider()->cameraImage('camera.x');

        $this->assertSame('JPEGBYTES', $frame->bytes);
        $this->assertSame('image/jpeg', $frame->mimeType);
        $this->assertSame('2026-12-12 10:00:00', $frame->fetchedAt->format('Y-m-d H:i:s'));
    }

    public function test_camera_returning_html_is_a_bad_response(): void
    {
        $this->http->fake([self::URL . '/*' => $this->http->response('<html>login</html>', 200, ['Content-Type' => 'text/html'])]);

        $this->assertSame(HomeException::BAD_RESPONSE, $this->catch(fn () => $this->provider()->cameraImage('camera.x'))->reason);
    }

    public function test_rejected_token_is_auth(): void
    {
        $this->http->fake([self::URL . '/*' => $this->http->response('', 401)]);

        $e = $this->catch(fn () => $this->provider()->ping());

        $this->assertSame(HomeException::AUTH, $e->reason);
        $this->assertSame(401, $e->status);
    }

    public function test_network_error_message_hides_address_and_token(): void
    {
        $this->http->fake(fn () => throw new ConnectionException(
            'cURL error 7: Failed to connect to 10.0.0.5 port 8123 token=' . self::TOKEN . ' for ' . self::URL . '/api/config'
        ));

        $e = $this->catch(fn () => $this->provider()->ping());

        $this->assertSame(HomeException::UNREACHABLE, $e->reason);
        $this->assertStringNotContainsString('10.0.0.5', $e->getMessage());
        $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
    }

    public function test_service_call_posts_data(): void
    {
        $this->http->fake([self::URL . '/api/services/button/press' => $this->http->response([])]);

        $this->provider()->callService('button', 'press', ['entity_id' => 'button.cam_ptz_left']);

        $this->http->assertSent(fn (Request $r) => $r->method() === 'POST' && $r['entity_id'] === 'button.cam_ptz_left');
    }

    public function test_service_name_is_validated_before_any_request(): void
    {
        $this->http->fake();

        $this->catch(fn () => $this->provider()->callService('button/../x', 'press', []));

        $this->http->assertNothingSent();
    }

    public function test_unconfigured_prototype_refuses_without_a_request(): void
    {
        $this->http->fake();

        $e = $this->catch(fn () => $this->provider([])->states());

        $this->assertSame(HomeException::NOT_CONFIGURED, $e->reason);
        $this->http->assertNothingSent();
    }

    public function test_validate_config(): void
    {
        $p = $this->provider([]);

        $errors = $p->validateConfig(['ha_url' => 'ftp://x', 'token' => '', 'cameras' => 'cam=sensor.not_a_camera']);
        $this->assertArrayHasKey('ha_url', $errors);
        $this->assertArrayHasKey('token', $errors);
        $this->assertStringContainsString('not a camera', $errors['cameras']);

        $dup = $p->validateConfig(['ha_url' => self::URL, 'token' => 't', 'sensors' => 'x=sensor.a', 'batteries' => 'x=sensor.b']);
        $this->assertStringContainsString('already used in sensors', $dup['batteries']);

        $this->assertSame([], $p->validateConfig(['ha_url' => self::URL, 'token' => 't', 'cameras' => 'cam=camera.x | covers=sofa']));
    }

    public function test_settings_come_from_the_config(): void
    {
        $s = $this->provider(['sensors' => 't=sensor.t'])->settings();

        $this->assertSame(['t'], array_keys($s->sensors));
        $this->assertSame(15.0, $s->maxSettleSeconds, 'defaults fill what the config leaves out');
    }

    // -------------------------------------------------------------------------

    private function provider(?array $config = null): HomeAssistantProvider
    {
        return new HomeAssistantProvider(
            $this->http,
            FactoryImmutable::getDefaultInstance(),
            new NullLogger(),
            $config ?? ['ha_url' => self::URL . '/', 'token' => self::TOKEN],
        );
    }

    private function catch(callable $fn): HomeException
    {
        try {
            $fn();
        } catch (HomeException $e) {
            return $e;
        }
        $this->fail('Expected HomeException');
    }
}
