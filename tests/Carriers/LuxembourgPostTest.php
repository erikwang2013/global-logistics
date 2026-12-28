<?php

declare(strict_types=1);

namespace GlobalLogistics\Tests\Carriers;

use GlobalLogistics\Carriers\International\LuxembourgPost;
use GlobalLogistics\Config;
use GlobalLogistics\Exceptions\AuthException;
use GlobalLogistics\Exceptions\LogisticsException;
use GlobalLogistics\Exceptions\TrackingNotFoundException;
use GlobalLogistics\Support\TrackStatus;
use GlobalLogistics\Tests\Support\FakeHttpClient;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class LuxembourgPostTest extends TestCase
{
    public function testQueryTrackParses(): void
    {
        $http = new FakeHttpClient();
        $http->handler = function (Request $request) {
            $this->assertSame('POST', $request->getMethod());
            $this->assertSame(
                'https://api.post.lu/services/trackandtrace-api/items',
                (string) $request->getUri()
            );
            $this->assertSame('application/json', $request->getHeaderLine('Accept'));
            $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
            $this->assertSame('test-key', $request->getHeaderLine('X-API-Key'));
            $this->assertJsonStringEqualsJsonString('["RR123456789LU"]', (string) $request->getBody());

            return new Response(200, ['Content-Type' => 'application/json'],
                file_get_contents(__DIR__ . '/../fixtures/luxembourg-post/track.json'));
        };

        $adapter = new LuxembourgPost(new Config(['luxembourg-post' => ['key' => 'test-key']]), $http);

        $tracking = $adapter->queryTrack('RR123456789LU');

        $this->assertSame('luxembourg-post', $tracking->carrierCode);
        $this->assertSame('RR123456789LU', $tracking->trackingNo);
        $this->assertSame(TrackStatus::DELIVERED, $tracking->status);
        $this->assertCount(3, $tracking->events);
        $this->assertSame(TrackStatus::IN_TRANSIT, $tracking->events[0]->status);
        $this->assertSame('The item has been registered', $tracking->events[0]->description);
        $this->assertSame('2026-08-11 08:00:00', $tracking->events[0]->occurredAt->format('Y-m-d H:i:s'));
        $this->assertSame('Luxembourg', $tracking->events[0]->location);
        $this->assertSame(TrackStatus::OUT_FOR_DELIVERY, $tracking->events[1]->status);
        $this->assertSame('Delivered', $tracking->latestDescription);
        $this->assertSame('2026-08-14 12:10:00', $tracking->deliveredAt->format('Y-m-d H:i:s'));
        $this->assertSame('FINAL_DELIVERED', $tracking->rawStatus);
    }

    public function testDescendingTracesAreReversed(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(200, ['Content-Type' => 'application/json'],
            json_encode([
                [
                    'trackingNumber' => 'RR123456789LU',
                    'statusCode' => 'FINAL_DELIVERED',
                    'events' => [
                        [
                            'eventTime' => '2026-08-14T12:10:00+02:00',
                            'eventDescription' => 'Delivered',
                            'eventLocation' => 'Luxembourg',
                            'statusCode' => 'DELIVERED',
                        ],
                        [
                            'eventTime' => '2026-08-11T08:00:00+02:00',
                            'eventDescription' => 'The item has been registered',
                            'eventLocation' => 'Luxembourg',
                            'statusCode' => 'REGISTERED',
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE));

        $adapter = new LuxembourgPost(new Config([]), $http);

        $tracking = $adapter->queryTrack('RR123456789LU');

        $this->assertSame('2026-08-11 08:00:00', $tracking->events[0]->occurredAt->format('Y-m-d H:i:s'));
        $this->assertSame(TrackStatus::DELIVERED, $tracking->events[1]->status);
    }

    public function testEmptyTracesThrowsTrackingNotFoundException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(200, ['Content-Type' => 'application/json'],
            file_get_contents(__DIR__ . '/../fixtures/luxembourg-post/empty.json'));

        $adapter = new LuxembourgPost(new Config([]), $http);

        $this->expectException(TrackingNotFoundException::class);
        $adapter->queryTrack('RR123456789LU');
    }

    public function testBusinessErrorThrowsLogisticsException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(400, ['Content-Type' => 'application/json'],
            file_get_contents(__DIR__ . '/../fixtures/luxembourg-post/error.json'));

        $adapter = new LuxembourgPost(new Config([]), $http);

        try {
            $adapter->queryTrack('RR123456789LU');
            $this->fail('expected LogisticsException');
        } catch (LogisticsException $e) {
            $this->assertStringContainsString('[LUXEMBOURG-POST 400] 接口错误', $e->getMessage());
        }
    }

    public function testAuthFailuresThrowAuthException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(401, [], 'unauthorized');

        $adapter = new LuxembourgPost(new Config([]), $http);

        try {
            $adapter->queryTrack('RR123456789LU');
            $this->fail('expected AuthException for HTTP 401');
        } catch (AuthException $e) {
            $this->assertStringContainsString('[LUXEMBOURG-POST 401] 认证失败', $e->getMessage());
        }
    }

    public function testNonArrayBodyThrowsLogisticsException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(200, ['Content-Type' => 'application/json'], '"boom"');

        $adapter = new LuxembourgPost(new Config([]), $http);

        $this->expectException(LogisticsException::class);
        $this->expectExceptionMessage('响应解析失败');

        $adapter->queryTrack('RR123456789LU');
    }

    public function testUnimplementedMethodsThrow(): void
    {
        $adapter = new LuxembourgPost(new Config([]), new FakeHttpClient());

        try {
            $adapter->subscribe('https://example.com/callback');
            $this->fail('expected LogisticsException');
        } catch (LogisticsException $e) {
            $this->assertSame('luxembourg-post subscribe 待实现', $e->getMessage());
        }
    }

    public function testMalformedEventListThrowsTrackingNotFoundException(): void
    {
        $http = new FakeHttpClient();
        $http->handler = fn (Request $request) => new Response(200, ['Content-Type' => 'application/json'],
            json_encode([['trackingNumber' => 'RR123456789LU', 'events' => 'oops']], JSON_UNESCAPED_UNICODE));

        $adapter = new LuxembourgPost(new Config([]), $http);

        try {
            $adapter->queryTrack('RR123456789LU');
            $this->fail('expected TrackingNotFoundException');
        } catch (TrackingNotFoundException $e) {
            $this->assertSame('RR123456789LU', $e->getMessage());
        }
    }
}
