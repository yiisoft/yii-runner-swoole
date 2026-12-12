<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Swoole\Http\Request;
use Yiisoft\Yii\Runner\Swoole\Internal\RequestConverter;
use Yiisoft\Yii\Runner\Swoole\Tests\Support\RequestConverterFactory;

use const UPLOAD_ERR_NO_FILE;
use const UPLOAD_ERR_OK;

final class RequestConverterTest extends TestCase
{
    private RequestConverter $converter;

    protected function setUp(): void
    {
        $this->converter = RequestConverterFactory::create();
    }

    public function testHostTakesPrecedenceOverListenerAddress(): void
    {
        $incoming = $this->request('example.test:9991');
        $request = $this->converter->convert($incoming);

        self::assertSame('http://example.test:9991/a%20b?q=x%2By', (string) $request->getUri());
        self::assertSame('example.test:9991', $request->getHeaderLine('Host'));
        self::assertSame('127.0.0.1', $request->getServerParams()['SERVER_ADDR']);
        self::assertSame(9501, $request->getServerParams()['SERVER_PORT']);
        self::assertSame('1.0', $request->getProtocolVersion());
    }

    public function testHostWithoutPortDoesNotInheritListenerPort(): void
    {
        $request = $this->converter->convert($this->request('example.test'));
        self::assertSame('example.test', $request->getUri()->getAuthority());
    }

    public function testSecureIpv6Host(): void
    {
        $incoming = $this->request('[::1]:8443');
        $incoming->server['https'] = 'on';
        $request = $this->converter->convert($incoming);
        self::assertSame('https://[::1]:8443/a%20b?q=x%2By', (string) $request->getUri());
    }

    public function testForwardedProtoCannotEnableHttps(): void
    {
        $incoming = $this->request('example.test:9443');
        $incoming->header['x-forwarded-proto'] = 'https';
        self::assertSame('http', $this->converter->convert($incoming)->getUri()->getScheme());
    }

    public function testForwardedProtoCannotDisableHttps(): void
    {
        $incoming = $this->request('example.test:9443');
        $incoming->server['https'] = 'on';
        $incoming->header['x-forwarded-proto'] = 'http';
        $request = $this->converter->convert($incoming);
        self::assertSame('https', $request->getUri()->getScheme());
        self::assertSame('on', $request->getServerParams()['HTTPS']);
    }

    public function testPhpStyleUploadsPreserveIndexesAndErrors(): void
    {
        $incoming = $this->request('example.test');
        $incoming->files = [
            'docs' => [
                'name' => ['page' => [2 => 'page.txt', 5 => '']],
                'type' => ['page' => [2 => 'text/plain', 5 => '']],
                'tmp_name' => ['page' => [2 => __FILE__, 5 => '']],
                'size' => ['page' => [2 => filesize(__FILE__), 5 => 0]],
                'error' => ['page' => [2 => UPLOAD_ERR_OK, 5 => UPLOAD_ERR_NO_FILE]],
            ],
            'other' => ['tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'name' => '', 'type' => ''],
        ];
        $files = RequestConverterFactory::create(parseFiles: true)->convert($incoming)->getUploadedFiles();
        self::assertSame(['docs', 'other'], array_keys($files));
        self::assertSame('page.txt', $files['docs']['page'][2]->getClientFilename());
        self::assertSame(UPLOAD_ERR_NO_FILE, $files['docs']['page'][5]->getError());
    }

    public function testMissingHostFallsBackToListener(): void
    {
        $incoming = $this->request('unused');
        $incoming->header = [];
        self::assertSame('127.0.0.1:9501', $this->converter->convert($incoming)->getUri()->getAuthority());
    }

    public function testMissingHostAndListenerAreRejected(): void
    {
        $incoming = Request::create();
        $incoming->parse("GET / HTTP/1.0\r\n\r\n");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing Host header and listener address.');
        $this->converter->convert($incoming);
    }

    public function testUploadedStreamContainsFileBytes(): void
    {
        $incoming = $this->request('example.test');
        $incoming->files = [
            'documents' => [
                'page' => [[
                    'tmp_name' => __FILE__,
                    'error' => UPLOAD_ERR_OK,
                    'size' => filesize(__FILE__),
                    'name' => 'page.txt',
                    'type' => 'text/plain',
                ]],
            ],
            'other' => ['tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'name' => '', 'type' => ''],
        ];
        $files = $this->converter->convert($incoming)->getUploadedFiles();
        self::assertSame(['documents', 'other'], array_keys($files));
        $file = $files['documents']['page'][0];

        self::assertSame(file_get_contents(__FILE__), (string) $file->getStream());
        self::assertSame('page.txt', $file->getClientFilename());
        self::assertSame('text/plain', $file->getClientMediaType());
        self::assertSame(filesize(__FILE__), $file->getSize());
        self::assertSame(UPLOAD_ERR_OK, $file->getError());
    }

    public function testMissingUploadHasNoTemporaryFile(): void
    {
        $incoming = $this->request('example.test');
        $incoming->files = [
            'avatar' => ['tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0, 'name' => '', 'type' => ''],
        ];
        $file = $this->converter->convert($incoming)->getUploadedFiles()['avatar'];
        self::assertSame(UPLOAD_ERR_NO_FILE, $file->getError());
    }

    public function testInvalidAuthorityIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->converter->convert($this->request('user@example.test'));
    }

    public function testNumericHeaderNameIsPreserved(): void
    {
        $incoming = Request::create();
        $incoming->parse("GET / HTTP/1.1\r\nHost: localhost\r\n123: value\r\n\r\n");
        $request = $this->converter->convert($incoming);
        self::assertSame('value', $request->getHeaderLine('123'));
    }

    public function testCookieHeaderIsRebuiltWhenOnlyParsedCookiesRemain(): void
    {
        $incoming = $this->request('example.test');
        $incoming->cookie = ['id' => '1', 'token' => 'a;b c'];
        $request = $this->converter->convert($incoming);
        self::assertSame('id=1; token=a%3Bb%20c', $request->getHeaderLine('Cookie'));
    }

    public function testFormAndRawBodyAreAvailableTogether(): void
    {
        $incoming = Request::create(['parse_body' => true]);
        $incoming->parse("POST / HTTP/1.1\r\nHost: example.test\r\nContent-Type: application/x-www-form-urlencoded\r\n"
            . "Content-Length: 7\r\n\r\nx=a%2Bb");
        $request = $this->converter->convert($incoming);

        self::assertSame(['x' => 'a+b'], $request->getParsedBody());
        self::assertSame('x=a%2Bb', (string) $request->getBody());
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
    }

    private function request(string $host): Request
    {
        $incoming = Request::create();
        $incoming->parse("GET /a%20b?q=x%2By HTTP/1.0\r\nHost: $host\r\n\r\n");
        $incoming->server['server_addr'] = '127.0.0.1';
        $incoming->server['server_port'] = 9501;
        return $incoming;
    }
}
