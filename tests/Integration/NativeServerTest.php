<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine\Http2\Client;
use Swoole\Http2\Request;

use function dirname;
use function is_resource;
use function strlen;
use function Swoole\Coroutine\run;

use const PHP_BINARY;

final class NativeServerTest extends TestCase
{
    /** @var resource */
    private static $process;
    private static int $port;
    private static string $certificate;
    private static string $key;

    public static function setUpBeforeClass(): void
    {
        self::$certificate = tempnam(sys_get_temp_dir(), 'swoole-cert');
        self::$key = tempnam(sys_get_temp_dir(), 'swoole-key');
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key);
        openssl_x509_export_to_file(openssl_csr_sign($request, null, $key, 1), self::$certificate);
        openssl_pkey_export_to_file($key, self::$key);

        self::$process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/server.php', self::$certificate, self::$key],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        stream_set_timeout($pipes[1], 10);
        self::$port = (int) fgets($pipes[1]);
        fclose($pipes[1]);
        if (self::$port === 0) {
            self::tearDownAfterClass();
            throw new RuntimeException('Swoole did not start.');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$process)) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            unlink(self::$certificate);
            unlink(self::$key);
        }
    }

    public function testSecureRequestUri(): void
    {
        [, $body] = $this->request('GET /path?x=1');
        self::assertSame('https://example.test:8443/path?x=1', $body);
    }

    public static function bodylessResponses(): iterable
    {
        yield ['GET /empty', 204];
        yield ['GET /cached', 304];
        yield ['HEAD /path', 200];
    }

    #[DataProvider('bodylessResponses')]
    public function testBodylessResponsesHaveNoImplicitLength(string $target, int $status): void
    {
        [$headers, $body] = $this->request($target, "Accept-Encoding: gzip\r\n\r\n");
        self::assertStringStartsWith("HTTP/1.1 $status ", $headers);
        self::assertStringNotContainsStringIgnoringCase('Content-Length:', $headers);
        self::assertSame('', $body);
    }

    public static function explicitLengths(): iterable
    {
        yield ['HEAD', '/known', 200];
        yield ['GET', '/cached-known', 304];
    }

    #[DataProvider('explicitLengths')]
    public function testPreservesExplicitLength(string $method, string $path, int $status): void
    {
        [$headers, $body] = $this->request("$method $path", "Accept-Encoding: gzip\r\n\r\n");
        self::assertStringStartsWith("HTTP/1.1 $status ", $headers);
        self::assertStringNotContainsStringIgnoringCase('Content-Encoding:', $headers);
        self::assertContentLength(5, $headers);
        self::assertSame('', $body);
    }

    #[RequiresPhpExtension('swoole', '>= 6.3.0')]
    #[DataProvider('explicitLengths')]
    public function testHttp2PreservesExplicitLength(string $method, string $path, int $status): void
    {
        $response = null;
        run(static function () use ($method, $path, &$response): void {
            $client = new Client('127.0.0.1', self::$port, true);
            $client->set(['timeout' => 5]);
            $client->connect();
            $request = new Request();
            $request->method = $method;
            $request->path = $path;
            $request->headers = ['host' => 'example.test', 'accept-encoding' => 'gzip'];
            $client->send($request);
            $response = $client->recv();
            $client->close();
        });

        self::assertSame($status, $response->statusCode);
        self::assertSame('5', $response->headers['content-length']);
        self::assertSame('', (string) $response->data);
    }

    public function testHeadPreservesExistingEncoding(): void
    {
        [$headers, $body] = $this->request('HEAD /encoded', "Accept-Encoding: gzip\r\n\r\n");
        self::assertMatchesRegularExpression('/^Content-Encoding: gzip\r?$/mi', $headers);
        self::assertContentLength(123, $headers);
        self::assertSame('', $body);
    }

    public function testCompressionByContentTypePreservesMultipleCookies(): void
    {
        [$headers, $body] = $this->request('GET /compress', "Accept-Encoding: gzip\r\n\r\n");
        self::assertMatchesRegularExpression('/^Content-Encoding: gzip\r?$/mi', $headers);
        self::assertContentLength(strlen($body), $headers);
        self::assertSame(str_repeat('example', 1024), gzdecode($body));
        preg_match_all('/^Set-Cookie: ([^\r\n]*)/mi', $headers, $cookies);
        self::assertSame(['a=1', 'b=2'], $cookies[1]);
    }

    public function testServerControlsResponseFraming(): void
    {
        [$headers, $body] = $this->request('GET /framing');
        self::assertStringNotContainsStringIgnoringCase('Transfer-Encoding:', $headers);
        self::assertContentLength(5, $headers);
        self::assertSame('Hello', $body);
    }

    public function testStreamedResponseUsesOnlyChunkedFraming(): void
    {
        [$headers, $body] = $this->request('GET /large');
        self::assertStringNotContainsStringIgnoringCase('Content-Length:', $headers);
        self::assertStringContainsStringIgnoringCase('Transfer-Encoding: chunked', $headers);
        self::assertStringEndsWith("\r\n0\r\n\r\n", $body);
        self::assertSame(1_048_577, substr_count($body, 'x'));
    }

    public function testUnreadableStreamReturnsCleanError(): void
    {
        [$headers, $body] = $this->request('GET /broken');
        self::assertStringStartsWith('HTTP/1.1 500 ', $headers);
        self::assertStringNotContainsString('X-Success', $headers);
        self::assertSame('Internal Server Error', $body);
    }

    public function testNestedMultipartUpload(): void
    {
        $part = "--boundary\r\nContent-Disposition: form-data; name=\"docs[page][]\"; filename=\"a.txt\"\r\n"
            . "Content-Type: text/plain\r\n\r\ninvoice\r\n--boundary--\r\n";
        [$headers, $body] = $this->request('POST /upload', "Content-Type: multipart/form-data; boundary=boundary\r\n"
            . 'Content-Length: ' . strlen($part) . "\r\n\r\n" . $part);
        self::assertStringStartsWith('HTTP/1.1 200 ', $headers);
        self::assertSame('invoice', $body);
    }

    private static function assertContentLength(int $expected, string $headers): void
    {
        preg_match_all('/^Content-Length:[ \t]*([^\r\n]*)/mi', $headers, $matches);
        self::assertSame([(string) $expected], $matches[1]);
    }

    private function request(string $target, string $payload = "\r\n"): array
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = stream_socket_client('tls://127.0.0.1:' . self::$port, timeout: 5, context: $context);
        stream_set_timeout($socket, 5);
        fwrite($socket, "$target HTTP/1.1\r\nHost: example.test:8443\r\nConnection: close\r\n" . $payload);
        $response = stream_get_contents($socket);
        fclose($socket);
        return explode("\r\n\r\n", $response, 2);
    }
}
