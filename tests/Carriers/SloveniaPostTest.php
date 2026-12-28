<?php

declare(strict_types=1);

namespace GlobalLogistics\Tests\Carriers;

use GlobalLogistics\Carriers\International\SloveniaPost;
use GlobalLogistics\Config;
use GlobalLogistics\Exceptions\AuthException;
use GlobalLogistics\Exceptions\LogisticsException;
use GlobalLogistics\Exceptions\TrackingNotFoundException;
use GlobalLogistics\Support\TrackStatus;
use GlobalLogistics\Tests\Support\FakeHttpClient;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class SloveniaPostTest extends TestCase
{
    public function testQueryTrackParses(): void
    {
        $http = new FakeHttpClient();
        $http->handler = function (Request $request) {
            $this->assertSame('POST', $request->getMethod());
            $this->assertSame(
                'https://en.posta.si/restservices/Posta.Si.RESTService/Data/getShipmentData',
                (string) $request->getUri()
            );
            $this->assertSame('application/json', $request->getHeaderLine('Accept'));
            $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
            $body = json_decode((string) $request->getBody(), true);
            $this->assertSame(['RR123456789SI'], $body['TrackingNumbers']);

            return new Response(200, ['Content-Type' => 'application/json'],
                file_get_contents(__DIR__ . '/../fixtures/slovenia-post/track.json'));
        };

        $adapter = new SloveniaPost(new Config(['slovenia-post' => ['key' => 'test-key']]), $http);

        $tracking = $adapter->queryTrack('RR123456789SI');

        $this->assertSame('slovenia-post', $tracking->carrierCode);
        $this->assertSame('RR123456789SI', $tracking->trackingNo);
        $this->assertSame(TrackStatus::DELIVERED, $tracking->status);
        $this->assertCount(3, $tracking->events);
        $this->assertSame(TrackStatus::IN_TRANSIT, $tracking->events[0]->status);
        $this->assertSame('V tranzitu', $tracking->events[0]->description);
        $this->assertSame('2026-08-11 08:00:00', $tracking->events[0]->occurredAt->format('Y-m-d H:i:s'));
        $this->assertSame('Maribor', $tracking->events[0]->location);
        $this->assertSame(TrackStatus::OUT_FOR_DELIVERY, $tracking->events[1]->status);
        $this->assertSame('Dostavljeno', $tracking->latestDescription);
        $this->assertSame('2026-08-14 12:10:00', $tracking->deliveredAt->format('Y-m-d H:i:s'));
        $this->assertSame('Dostavljeno', $tracking->rawStatus);
    }

    public function testDescendingTracesAreReversed(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(200, ['Content-Type' => 'application/json'],
            json_encode([
                'Data' => [
                    [
                        'Parcels' => [
                            [
                                'PackageStatus' => 'Dostavljeno',
                                'Events' => [
                                    [
                                        'EventDateTime' => '2026-08-14T12:10:00+02:00',
                                        'EventText' => 'Dostavljeno',
                                        'EventCode' => 'DOST',
                                    ],
                                    [
                                        'EventDateTime' => '2026-08-11T08:00:00+02:00',
                                        'EventText' => 'V tranzitu',
                                        'EventCode' => 'TRNZ',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE));

        $adapter = new SloveniaPost(new Config(['slovenia-post' => ['key' => 'test-key']]), $http);

        $tracking = $adapter->queryTrack('RR123456789SI');

        $this->assertSame('2026-08-11 08:00:00', $tracking->events[0]->occurredAt->format('Y-m-d H:i:s'));
        $this->assertSame(TrackStatus::DELIVERED, $tracking->events[1]->status);
    }

    public function testEmptyTracesThrowsTrackingNotFoundException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(200, ['Content-Type' => 'application/json'],
            file_get_contents(__DIR__ . '/../fixtures/slovenia-post/empty.json'));

        $adapter = new SloveniaPost(new Config([]), $http);

        $this->expectException(TrackingNotFoundException::class);
        $adapter->queryTrack('RR123456789SI');
    }

    public function testBusinessErrorThrowsLogisticsException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(400, ['Content-Type' => 'application/json'],
            file_get_contents(__DIR__ . '/../fixtures/slovenia-post/error.json'));

        $adapter = new SloveniaPost(new Config([]), $http);

        try {
            $adapter->queryTrack('RR123456789SI');
            $this->fail('expected LogisticsException');
        } catch (LogisticsException $e) {
            $this->assertStringContainsString('[SLOVENIA-POST 400] 接口错误', $e->getMessage());
        }
    }

    public function testAuthFailuresThrowAuthException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(401, [], 'unauthorized');

        $adapter = new SloveniaPost(new Config([]), $http);

        try {
            $adapter->queryTrack('RR123456789SI');
            $this->fail('expected AuthException for HTTP 401');
        } catch (AuthException $e) {
            $this->assertStringContainsString('[SLOVENIA-POST 401] 认证失败', $e->getMessage());
        }
    }

    public function testNonArrayBodyThrowsLogisticsException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(200, ['Content-Type' => 'application/json'], '"boom"');

        $adapter = new SloveniaPost(new Config([]), $http);

        $this->expectException(LogisticsException::class);
        $this->expectExceptionMessage('响应解析失败');

        $adapter->queryTrack('RR123456789SI');
    }

    public function testUnimplementedMethodsThrow(): void
    {
        $adapter = new SloveniaPost(new Config([]), new FakeHttpClient());

        try {
            $adapter->subscribe('https://example.com/callback');
            $this->fail('expected LogisticsException');
        } catch (LogisticsException $e) {
            $this->assertSame('slovenia-post subscribe 待实现', $e->getMessage());
        }
    }

    public function testDottedDateIsNotTruncatedAsMicroseconds(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(200, ['Content-Type' => 'application/json'],
            json_encode(['Data' => [['Parcels' => [['PackageStatus' => 'Dostavljeno', 'Events' => [['EventDateTime' => '14.08.2026', 'EventText' => 'Dostavljeno', 'EventCode' => 'DOST']]]]]]], JSON_UNESCAPED_UNICODE));

        $adapter = new SloveniaPost(new Config([]), $http);
        $tracking = $adapter->queryTrack('RR123456789SI');

        $this->assertNotNull($tracking->events[0]->occurredAt);
        $this->assertSame('2026-08-14', $tracking->events[0]->occurredAt->format('Y-m-d'));
    }

    public function testMalformedEventListThrowsTrackingNotFoundException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(200, ['Content-Type' => 'application/json'],
            json_encode(['Data' => [['Parcels' => [['PackageStatus' => 'x', 'Events' => 'oops']]]]], JSON_UNESCAPED_UNICODE));

        $adapter = new SloveniaPost(new Config([]), $http);

        try {
            $adapter->queryTrack('RR123456789SI');
            $this->fail('expected TrackingNotFoundException');
        } catch (TrackingNotFoundException $e) {
            $this->assertSame('RR123456789SI', $e->getMessage());
        }
    }
}
