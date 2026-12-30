<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\Retries;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\TestCase;
use Predis\Client as Predis;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;

require_once __DIR__ . '/Support/Retries.php';

final class TransportTest extends TestCase
{
    /** @var resource|null */
    private $server;

    private function loopback(string $protocol = 'http', bool $slowBody = false): string
    {
        $this->server = proc_open([PHP_BINARY, '-n', __DIR__ . '/../fixtures/loopback.php', $protocol, ...($slowBody ? ['slow'] : [])],
            [1 => ['pipe', 'w']], $pipes);
        $address = trim(fgets($pipes[1]));
        self::assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', $address);

        return $protocol === 'http' ? "http://$address/canary?token=canary" : "tcp://$address";
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            self::assertSame(0, proc_close($this->server));
        }
    }

    public function testCurl(): void
    {
        $curl = curl_init($this->loopback());
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 5]);
        self::assertSame('ok', curl_exec($curl));
    }

    public function testGuzzle(): void
    {
        $request = new Request('GET', $this->loopback(), ['X-canary' => 'canary']);
        self::assertSame('ok', (string) (new Client(['proxy' => '']))->send($request)->getBody());
    }

    public function testGuzzleStream(): void
    {
        $client = new Client(['handler' => new StreamHandler(), 'proxy' => '']);
        self::assertSame('ok', (string) $client->get($this->loopback())->getBody());
    }

    public function testLaravel(): void
    {
        $response = (new Factory())->withOptions(['proxy' => ''])->get($this->loopback());
        self::assertSame('ok', $response->body());
    }

    public function testSymfonyMulti(): void
    {
        $client = new CurlHttpClient(['no_proxy' => '*']);
        self::assertSame('ok', $client->request('GET', $this->loopback())->getContent());
    }

    public function testSymfonyNative(): void
    {
        $client = new NativeHttpClient(['no_proxy' => '*']);
        self::assertSame('ok', $client->request('GET', $this->loopback())->getContent());
    }

    /** Once the headers arrive, the native client waits for the body in stream_select(). */
    public function testSymfonyNativeSlowBody(): void
    {
        $client = new NativeHttpClient(['no_proxy' => '*']);
        self::assertSame('ok', $client->request('GET', $this->loopback(slowBody: true))->getContent());
    }

    /** An idle cURL handle in the same test did not wait for the stream. */
    public function testStreamAfterCurl(): void
    {
        $multi = curl_multi_init();
        curl_multi_exec($multi, $running); // site: idle curl
        $stream = fopen($this->loopback(slowBody: true), 'r');
        $read = [$stream];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 5)); // site: stream wait
        self::assertSame('ok', stream_get_contents($stream));
    }

    /** The same function on a child's pipe is a process wait. */
    public function testChildOutput(): void
    {
        $child = proc_open([PHP_BINARY, '-n', '-r', 'usleep(30000); echo "ok";'], [1 => ['pipe', 'w']], $pipes);
        $read = [$pipes[1]];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 5)); // site: child output
        proc_close($child);
    }

    /** Back-off stays the larger share of the sleep even if a loaded scheduler
     * stretches the test's own pause: 400 ms of retries against 20 ms. */
    public function testLibraryRetries(): void
    {
        Retries::exhaust(backoffMs: 200);
        usleep(20_000);
        self::assertTrue(true);
    }

    public function testDeliberatePauseBetweenRequests(): void
    {
        $curl = curl_init(Retries::refused());
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '']);
        self::assertFalse(curl_exec($curl));
        // A vendor sleep wrapper with no HTTP client on the stack is not back-off.
        Sleep::usleep(20_000);
        self::assertFalse(curl_exec($curl));
    }

    public function testRetriesWhileChildRuns(): void
    {
        $child = proc_open([PHP_BINARY, '-n', '-r', 'usleep(1000);'], [], $pipes);
        Retries::exhaust(backoffMs: 200);
        self::assertSame(0, proc_close($child));
    }

    public function testFakesNeverReachATransport(): void
    {
        $url = 'http://canary.invalid/';
        $guzzle = new Client(['handler' => new MockHandler([new Response()])]);
        self::assertSame(200, $guzzle->send(new Request('GET', $url))->getStatusCode());
        self::assertSame(200, (new MockHttpClient())->request('GET', $url)->getStatusCode());
        self::assertTrue((new Factory())->fake()->get($url)->ok());
    }

    public function testRedisClients(): void
    {
        $client = new Predis($this->loopback('redis'));
        self::assertNull($client->get('key-canary'));
        self::assertSame([], $client->keys('pattern-canary'));
        $connection = new PredisConnection($client);
        self::assertSame('OK', (string) $connection->set('key-canary', 'value-canary'));
        self::assertSame('OK', (string) $connection->flushDB());
        $client->disconnect();
    }

    public function testNoSweep(): void
    {
        $client = new Predis($this->loopback('redis'));
        self::assertNull($client->get('keys'));
        $client->disconnect();
    }

    public function testPhpRedisWhenInstalled(): void
    {
        if (!extension_loaded('redis')) {
            $this->expectNotToPerformAssertions();
            return;
        }
        $client = new \Redis();
        $port = parse_url($this->loopback('redis'), PHP_URL_PORT);
        self::assertTrue($client->connect('127.0.0.1', $port, 5));
        self::assertTrue($client->set('key-canary', 'value-canary'));
        self::assertSame([], $client->keys('pattern-canary'));
        self::assertTrue($client->flushAll());
        $client->close();
    }
}
