<?php

declare(strict_types=1);

namespace GlobalLogistics\Http;

use GlobalLogistics\Exceptions\NetworkException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class RetryingClient implements ClientInterface
{
    public function __construct(
        private readonly ClientInterface $inner,
        private readonly int $maxRetries = 2,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $attempts = 0;
        while (true) {
            try {
                $response = $this->inner->sendRequest($request);
            } catch (NetworkExceptionInterface $e) {
                $attempts++;

                if ($attempts > $this->maxRetries) {
                    throw new NetworkException(
                        '网络请求失败：' . $e->getMessage(),
                        request: $request,
                        previous: $e,
                    );
                }

                self::rewindBody($request);
                usleep(200_000 * (2 ** ($attempts - 1))); // 指数退避：200ms, 400ms, ...

                continue;
            }

            $attempts++;

            if ($response->getStatusCode() < 500 || $attempts > $this->maxRetries) {
                return $response;
            }

            self::rewindBody($request);
            usleep(200_000 * (2 ** ($attempts - 1))); // 指数退避：200ms, 400ms, ...
        }
    }

    private static function rewindBody(RequestInterface $request): void
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
    }
}
