<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests;

use HttpSoft\Message\ServerRequestFactory;
use HttpSoft\Message\StreamFactory;
use HttpSoft\Message\UploadedFileFactory;
use HttpSoft\Message\UriFactory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Swoole\Http\Request;
use Yiisoft\Yii\Runner\Swoole\Internal\RequestConverter;

use const UPLOAD_ERR_NO_FILE;
use const UPLOAD_ERR_OK;

final class RequestConverterTest extends TestCase
{
    private RequestConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new RequestConverter(
            new ServerRequestFactory(),
            new UriFactory(),
            new UploadedFileFactory(),
            new StreamFactory(),
        );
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

    public function testMissingHostFallsBackToListener(): void
    {
        $incoming = $this->request('unused');
        $incoming->header = [];
        self::assertSame('127.0.0.1:9501', $this->converter->convert($incoming)->getUri()->getAuthority());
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
