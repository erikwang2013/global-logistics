<?php

declare(strict_types=1);

namespace GlobalLogistics\Tests\Carriers;

use GlobalLogistics\Carriers\International\Dhl;
use GlobalLogistics\Config;
use GlobalLogistics\Exceptions\AuthException;
use GlobalLogistics\Exceptions\LogisticsException;
use GlobalLogistics\Exceptions\TrackingNotFoundException;
use GlobalLogistics\Support\TrackStatus;
use GlobalLogistics\Tests\Support\FakeHttpClient;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class DhlTest extends TestCase
{
    public function testQueryTrackParses(): void
    {
        $http = new FakeHttpClient();
        $http->handler = function (Request $request) {
            if ($request->getUri()->getPath() === '/mydhlapi/auth') {
                return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"tok-dhl","expires_in":3600}');
            }

            $this->assertSame('Bearer tok-dhl', $request->getHeaderLine('Authorization'));
            $this->assertStringContainsString('trackingNumber=DHL1234567890', $request->getUri()->getQuery());

            return new Response(200, ['Content-Type' => 'application/json'],
                file_get_contents(__DIR__ . '/../fixtures/dhl/track.json'));
        };

        $adapter = new Dhl(
            new Config(['dhl' => ['client_id' => 'test-dhl-client-id', 'client_secret' => 'test-dhl-client-secret']]),
            $http,
        );

        $tracking = $adapter->queryTrack('DHL1234567890');

        $this->assertSame('dhl', $tracking->carrierCode);
        $this->assertSame(TrackStatus::DELIVERED, $tracking->status);
        $this->assertCount(2, $tracking->events);
        $this->assertSame('Frankfurt, DE', $tracking->events[0]->location);
        $this->assertSame('Processed', $tracking->events[0]->description);
        $this->assertSame('Delivered', $tracking->latestDescription);
        $this->assertNotNull($tracking->deliveredAt);
        $this->assertSame('2026-08-15T18:30:00', $tracking->events[1]->occurredAt?->format('Y-m-d\TH:i:s'));
    }

    public function testQueryTrackThrowsWhenNoShipment(): void
    {
        $http = new FakeHttpClient();
        $http->handler = function (Request $request) {
            if ($request->getUri()->getPath() === '/mydhlapi/auth') {
                return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"tok-dhl","expires_in":3600}');
            }

            return new Response(200, ['Content-Type' => 'application/json'],
                file_get_contents(__DIR__ . '/../fixtures/dhl/empty.json'));
        };

        $adapter = new Dhl(
            new Config(['dhl' => ['client_id' => 'test-dhl-client-id', 'client_secret' => 'test-dhl-client-secret']]),
            $http,
        );

        $this->expectException(TrackingNotFoundException::class);

        $adapter->queryTrack('DHL1234567890');
    }

    public function testQueryTrackMapsHttpError(): void
    {
        $http = new FakeHttpClient();
        $http->handler = function (Request $request) {
            if ($request->getUri()->getPath() === '/mydhlapi/auth') {
                return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"tok-dhl","expires_in":3600}');
            }

            return new Response(401, ['Content-Type' => 'application/json'], '{"title":"Unauthorized"}');
        };

        $adapter = new Dhl(
            new Config(['dhl' => ['client_id' => 'test-dhl-client-id', 'client_secret' => 'test-dhl-client-secret']]),
            $http,
        );

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('[DHL 401] 认证失败');

        $adapter->queryTrack('DHL1234567890');
    }

    public function testEventStatusCodeUnmappedFallsBackToShipmentStatus(): void
    {
        $http = new FakeHttpClient();
        $http->handler = function (Request $request) {
            if ($request->getUri()->getPath() === '/mydhlapi/auth') {
                return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"tok-dhl","expires_in":3600}');
            }

            $body = json_encode([
                'shipments' => [
                    [
                        'id' => 'SHIP-67890',
                        'status' => ['statusCode' => 'transit'],
                        'events' => [
                            [
                                'timestamp' => '2026-08-14T10:00:00',
                                'location' => ['address' => ['city' => 'Frankfurt', 'countryCode' => 'DE']],
                                'description' => 'Processed',
                                'statusCode' => 'held',
                            ],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR);

            return new Response(200, ['Content-Type' => 'application/json'], $body);
        };

        $adapter = new Dhl(
            new Config(['dhl' => ['client_id' => 'test-dhl-client-id', 'client_secret' => 'test-dhl-client-secret']]),
            $http,
        );

        $tracking = $adapter->queryTrack('DHL1234567890');

        $this->assertSame(TrackStatus::IN_TRANSIT, $tracking->status);
        $this->assertSame(TrackStatus::IN_TRANSIT, $tracking->events[0]->status);
        $this->assertSame('transit', $tracking->rawStatus);
    }

    public function testQueryTrackThrowsOnNonArrayBody(): void
    {
        $http = new FakeHttpClient();
        $http->handler = function (Request $request) {
            if ($request->getUri()->getPath() === '/mydhlapi/auth') {
                return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"tok-dhl","expires_in":3600}');
            }

            return new Response(200, ['Content-Type' => 'application/json'], '"boom"');
        };

        $adapter = new Dhl(
            new Config(['dhl' => ['client_id' => 'test-dhl-client-id', 'client_secret' => 'test-dhl-client-secret']]),
            $http,
        );

        $this->expectException(LogisticsException::class);
        $this->expectExceptionMessage('[DHL] 响应解析失败');

        $adapter->queryTrack('DHL1234567890');
    }

    public function testMalformedEventListThrowsTrackingNotFoundException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = function (Request $request) {
            if ($request->getUri()->getPath() === '/mydhlapi/auth') {
                return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"tok-dhl","expires_in":3600}');
            }

            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'shipments' => [
                    ['status' => ['statusCode' => 'transit'], 'events' => 'oops'],
                ],
            ], JSON_UNESCAPED_UNICODE));
        };

        $adapter = new Dhl(
            new Config(['dhl' => ['client_id' => 'test-dhl-client-id', 'client_secret' => 'test-dhl-client-secret']]),
            $http,
        );

        try {
            $adapter->queryTrack('DHL1234567890');
            $this->fail('expected TrackingNotFoundException');
        } catch (TrackingNotFoundException $e) {
            $this->assertSame('DHL1234567890', $e->getMessage());
        }
    }
}
