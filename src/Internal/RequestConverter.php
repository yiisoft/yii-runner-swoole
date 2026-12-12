<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Internal;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriFactoryInterface;
use Swoole\Http\Request;

use function array_change_key_case;
use function array_map;
use function http_build_query;
use function in_array;
use function is_array;
use function is_int;
use function str_contains;
use function strpbrk;
use function substr;

use const CASE_UPPER;
use const PHP_QUERY_RFC3986;
use const UPLOAD_ERR_OK;

/**
 * Builds PSR-7 requests from Swoole request data and listener settings.
 *
 * @internal
 */
final readonly class RequestConverter
{
    /** @param list<int> $securePorts */
    public function __construct(
        private ServerRequestFactoryInterface $requestFactory,
        private UriFactoryInterface $uriFactory,
        private UploadedFileFactoryInterface $uploadedFileFactory,
        private StreamFactoryInterface $streamFactory,
        private array $securePorts,
        private bool $parseFiles,
    ) {}

    public function convert(Request $incoming): ServerRequestInterface
    {
        /**
         * @var array{
         *     request_method: string, request_uri: string, server_protocol: string,
         *     server_addr: string, server_port: int, query_string?: string, https?: string, ...
         * } $server
         */
        $server = $incoming->server;
        /** @var array<string, string> $headers */
        $headers = $incoming->header ?? [];
        if (isset($server['server_port']) && in_array($server['server_port'], $this->securePorts, true)) {
            $server['https'] = 'on';
        }
        $scheme = isset($server['https']) && $server['https'] !== 'off' ? 'https' : 'http';
        $authority = $headers['host'] ?? null;
        if ($authority === null) {
            $address = $server['server_addr'];
            $authority = (str_contains($address, ':') ? "[$address]" : $address) . ':' . $server['server_port'];
        } elseif (strpbrk($authority, "@/\\?# \t\r\n") !== false) {
            throw new InvalidArgumentException('Invalid Host header.');
        }

        $uri = $this->uriFactory->createUri("$scheme://$authority")
            ->withPath($server['request_uri'])
            ->withQuery($server['query_string'] ?? '');
        $request = $this->requestFactory->createServerRequest(
            $server['request_method'],
            $uri,
            array_change_key_case($server, CASE_UPPER),
        );

        // Swoole removes the Cookie header when it parses cookies.
        /** @var array $cookies */
        $cookies = $incoming->cookie ?? [];
        if ($cookies !== [] && !isset($headers['cookie'])) {
            $headers['cookie'] = http_build_query($cookies, '', '; ', PHP_QUERY_RFC3986);
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request
            ->withProtocolVersion(substr($server['server_protocol'], 5))
            ->withCookieParams($cookies)
            ->withQueryParams($incoming->get ?? [])
            ->withParsedBody($incoming->post ?? null)
            ->withBody($this->streamFactory->createStream($incoming->rawContent()))
            ->withUploadedFiles($this->convertFiles($incoming->files ?? []));
    }

    /**
     * @param array<array-key, array> $files Swoole nests file records by form field name and index.
     * @return array<array-key, UploadedFileInterface|array>
     */
    private function convertFiles(array $files): array
    {
        $uploads = [];
        foreach ($files as $key => $file) {
            // With http_parse_files, Swoole groups nested uploads by attribute like PHP's $_FILES.
            if ($this->parseFiles && is_array($file['error'] ?? null)) {
                $records = [];
                foreach ($file['error'] as $index => $error) {
                    $records[$index] = array_map(static fn(array $column): mixed => $column[$index], $file);
                }
                $uploads[$key] = $this->convertFiles($records);
                continue;
            }
            if (!is_int($file['error'] ?? null)) {
                $uploads[$key] = $this->convertFiles($file);
                continue;
            }

            /** @var array{tmp_name: string, size: int, error: int, name: string, type: string} $file */
            $stream = $file['error'] === UPLOAD_ERR_OK
                ? $this->streamFactory->createStreamFromFile($file['tmp_name'])
                : $this->streamFactory->createStream();
            $uploads[$key] = $this->uploadedFileFactory->createUploadedFile(
                $stream,
                $file['size'],
                $file['error'],
                $file['name'],
                $file['type'],
            );
        }
        return $uploads;
    }
}
