<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Internal;

use Closure;
use RuntimeException;
use Swoole\Http\Server;

use function version_compare;

use const SWOOLE_PROCESS;

/**
 * Creates and configures a native HTTP server before any workers start.
 *
 * @internal
 */
final readonly class ServerFactory
{
    private string $version;

    public function __construct(string|false $version)
    {
        if ($version === false) {
            throw new RuntimeException('The Swoole extension is required.');
        }
        $this->version = $version;
    }

    /**
     * @param array<string, mixed> $settings
     * @param (Closure(string, int): Server)|null $factory
     */
    public function create(string $host, int $port, array $settings, ?Closure $factory): Server
    {
        $server = $factory === null ? new Server($host, $port, SWOOLE_PROCESS) : $factory($host, $port);
        $server->set(['enable_coroutine' => false] + $settings);

        foreach ($server->ports ?? [] as $listener) {
            $this->checkProtocol((bool) ($listener->setting['open_http2_protocol'] ?? false));
        }
        return $server;
    }

    private function checkProtocol(bool $http2): void
    {
        // Older HTTP/2 implementations replace HEAD and 304 lengths with the empty body size.
        if ($http2 && version_compare($this->version, '6.3.0', '<')) {
            throw new RuntimeException('HTTP/2 requires Swoole 6.3 or later.');
        }
    }
}
