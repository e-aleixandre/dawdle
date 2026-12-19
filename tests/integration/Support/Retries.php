<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use RuntimeException;

/** Connection failures on the local machine, without an external service. */
final class Retries
{
    public static function refused(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        return "http://$address/canary?token=canary";
    }

    /** Three attempts with library back-off between them. */
    public static function exhaust(int $backoffMs = 20): void
    {
        $stack = HandlerStack::create(new CurlHandler());
        $stack->push(Middleware::retry(
            static fn (int $retries, $request, $response, $error): bool => $retries < 2 && $error instanceof ConnectException,
            static fn (): int => $backoffMs,
        ));
        try {
            // TCP refusal can take longer than the back-off on a busy runner. A socket below a
            // non-directory fails locally on every attempt, still through Guzzle and real cURL.
            $client = new Client(['handler' => $stack, 'proxy' => '', 'curl' => [CURLOPT_UNIX_SOCKET_PATH => '/dev/null/http.sock']]);
            $client->get('http://127.0.0.1/canary?token=canary');
        } catch (ConnectException) {
            return;
        }
        throw new RuntimeException('Expected a refused connection');
    }
}
