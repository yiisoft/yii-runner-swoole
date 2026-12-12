<?php

declare(strict_types=1);

namespace Swoole\Http;

use Swoole\Server\Port;

// Native extension properties are untyped in reflection.
class Request
{
    /**
     * @var array{
     *     request_method: string, request_uri: string, server_protocol: string,
     *     server_addr?: string, server_port?: int, query_string?: string, https?: string,
     *     path_info?: string, request_time?: int, request_time_float?: float, master_time?: int,
     *     remote_addr?: string, remote_port?: int, server_software?: string,
     * }
     */
    public array $server;

    /** @var array<array-key, string>|null */
    public ?array $header;

    public ?array $get;
    public ?array $post;
    public ?array $cookie;

    /** @var array<array-key, array>|null */
    public ?array $files;
}

class Server
{
    /** @var list<Port>|null */
    public ?array $ports;

    /** @var array<string, mixed>|null */
    public ?array $setting;
}

class Response
{
    /** @param string|array<array-key, string> $value */
    public function header(string $key, string|array $value, bool $format = true): bool {}
}

namespace Swoole\Server;

class Port
{
    public string $host;
    public bool $ssl;

    /** @var array<string, mixed>|null */
    public ?array $setting;
}
