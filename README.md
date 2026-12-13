<p align="center">
    <a href="https://github.com/yiisoft" target="_blank">
        <img src="https://yiisoft.github.io/docs/images/yii_logo.svg" height="100px" alt="Yii">
    </a>
    <h1 align="center">Yii Framework Swoole Runner</h1>
    <br>
</p>

[![Latest Stable Version](https://poser.pugx.org/yiisoft/yii-runner-swoole/v)](https://packagist.org/packages/yiisoft/yii-runner-swoole)
[![Total Downloads](https://poser.pugx.org/yiisoft/yii-runner-swoole/downloads)](https://packagist.org/packages/yiisoft/yii-runner-swoole)
[![Build status](https://github.com/yiisoft/yii-runner-swoole/actions/workflows/build.yml/badge.svg?branch=master)](https://github.com/yiisoft/yii-runner-swoole/actions/workflows/build.yml?query=branch%3Amaster)
[![Code Coverage](https://codecov.io/gh/yiisoft/yii-runner-swoole/branch/master/graph/badge.svg)](https://codecov.io/gh/yiisoft/yii-runner-swoole)
[![Mutation testing badge](https://img.shields.io/endpoint?style=flat&url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fyiisoft%2Fyii-runner-swoole%2Fmaster)](https://dashboard.stryker-mutator.io/reports/github.com/yiisoft/yii-runner-swoole/master)
[![Static analysis](https://github.com/yiisoft/yii-runner-swoole/actions/workflows/static.yml/badge.svg?branch=master)](https://github.com/yiisoft/yii-runner-swoole/actions/workflows/static.yml?query=branch%3Amaster)
[![type-coverage](https://shepherd.dev/github/yiisoft/yii-runner-swoole/coverage.svg)](https://shepherd.dev/github/yiisoft/yii-runner-swoole)
[![psalm-level](https://shepherd.dev/github/yiisoft/yii-runner-swoole/level.svg)](https://shepherd.dev/github/yiisoft/yii-runner-swoole)

Run a Yii HTTP application with [Swoole](https://github.com/swoole/swoole-src). Each worker boots Yii once,
handles requests sequentially, and resets stateful services between requests.

## Requirements

- PHP 8.2–8.5 CLI with the native Swoole 6 extension, version 6.2.0 or later (`ext-swoole`). OpenSwoole is unsupported.
- HTTP/2 listeners require Swoole 6.3 or later. Earlier versions overwrite the content length on
  `HEAD` and `304` responses, so the runner rejects this configuration before startup.
- A Yii HTTP application with PSR-17 factories for server requests, URIs, streams, and uploaded files.

## Installation

Install Swoole, enable it for CLI PHP, and verify that PHP loads it.

```shell
pecl install swoole
php --ri swoole
```

Install the package with Composer.

```shell
composer require yiisoft/yii-runner-swoole
```

If no stable version is available yet, use `composer require yiisoft/yii-runner-swoole:dev-master`.

## Usage

In a Yii application that uses `App\Environment`, create `server.php` in the project root.

```php
<?php

declare(strict_types=1);

use App\Environment;
use Yiisoft\Yii\Runner\Swoole\SwooleApplicationRunner;

require_once __DIR__ . '/src/bootstrap.php';

$runner = new SwooleApplicationRunner(
    rootPath: __DIR__,
    debug: Environment::appDebug(),
    checkEvents: Environment::appDebug(),
    environment: Environment::appEnv(),
    host: '127.0.0.1',
    port: 9501,
    settings: [
        'enable_static_handler' => true,
        'document_root' => __DIR__ . '/public',
        'static_handler_locations' => ['/assets/', '/favicon.ico', '/favicon.svg', '/robots.txt'],
        'worker_num' => 4,
        'max_request' => 10000,
    ],
);
$runner->run();
```

Run `php server.php` and open [the application](http://127.0.0.1:9501/). Stop the server with Ctrl+C.

The runner listens on `127.0.0.1` port `9501` by default. To accept connections from outside a container,
set `host` to `0.0.0.0` and publish the port. The `settings` array passes options to `Swoole\Http\Server::set()`.
The example starts four workers and asks Swoole to recycle each after about 10,000 requests.

The [Yii application template](https://github.com/yiisoft/app) publishes stylesheets under `public/assets/`.
The example lets Swoole serve requests for `/assets/`, the favicons, and `robots.txt` directly from `public/`.
Without a static file handler, Yii routes requests for published files and can return an HTML 404 page
instead of CSS.

Adjust `static_handler_locations` to match your public files. Keep PHP scripts such as `index.php` outside
these locations. If a reverse proxy serves all static files, omit `enable_static_handler`, `document_root`,
and `static_handler_locations`.

To customize server creation, pass a `serverFactory` closure that accepts the host and port and returns a new
`Swoole\Http\Server`. The runner applies `settings`, registers its worker and request callbacks, and starts the server.
Secondary listeners with their own `Request` callbacks keep them. The runner handles requests on the other
listeners and determines HTTPS from the listener that accepted the connection.

## Worker lifecycle

The runner uses the standard Yii web configuration groups. After Swoole forks a worker, the runner builds
the container, runs bootstrap callbacks, optionally checks event configuration, and starts the application.
Open database connections in the worker to avoid sharing sockets across processes.

The runner converts incoming requests to PSR-7, sets the `applicationStartTime` attribute, and routes application
errors through Yii's `ErrorCatcher`. If conversion fails, the worker sends a generic HTTP 500 response.
After each request the runner calls `Application::afterEmit()` and resets services through `StateResetter`.
It calls `Application::shutdown()` when the worker stops.

Register a `reset` callback in the DI definition of each service that stores request data. The runner requires
`yiisoft/di` 1.5 or later so the resetter includes services first created during a request. Close native sessions
before the next request. The runner disables coroutine request handling and rejects `enable_coroutine: true`
because overlapping requests would share the same container. Increase `worker_num` for more concurrency.

## HTTP conversion

The request URI uses the client’s `Host` header, including its port. If the header is absent, the runner uses
the listening address and port. For wildcard listeners (`0.0.0.0` or `::`), the runner uses Swoole’s `server_addr`.
Swoole can report `127.0.0.1` for other IPv4 loopback addresses. Bind to a specific address if you need to
distinguish them for requests without a `Host` header.

Requests on a TLS listener use HTTPS. Behind a reverse proxy, configure trusted proxy middleware to interpret
forwarded headers.

Uploaded files are available as PSR-7 streams. Nested fields retain their names and indexes with either value of
`http_parse_files`. Move files you need to keep before the request ends, while Swoole’s temporary files still exist.

Swoole normally parses cookies. If it removes the original `Cookie` header, the runner reconstructs the
header from the parsed parameters with percent encoding. Its spelling can differ from the original header.
If you set `http_parse_cookie` to `false`, the raw header is available and Swoole leaves the cookie parameters empty.

`SwooleEmitter` forwards the response status, reason phrase, and headers. It skips the body for `HEAD` requests
and statuses that disallow a body. It reads non-seekable streams, streams larger than 1 MiB, and
streams of unknown size in chunks of up to 64 KiB.
To change that size, pass `emitter: new SwooleEmitter(chunkSize: 131_072)` to the runner. Import
`Yiisoft\Yii\Runner\Swoole\SwooleEmitter` first.

Swoole handles transfer encoding and content length. The emitter preserves an explicit content length for
HEAD and 304 responses where allowed. If the first read fails, the worker sends a generic HTTP 500 response.
If a later read fails, the emitter closes the connection so clients can detect an incomplete response.
If Swoole rejects the status, a header, a write, or the end of the response, the emitter closes the
connection and returns `false`.
In that case, or when conversion, error rendering, or emission throws, the runner passes `null` to
`Application::afterEmit()`. It does not retry a partially sent response.

## Documentation

- [Manual Swoole integration without this runner](https://github.com/yiisoft/docs/blob/master/src/guide/tutorial/using-yii-with-swoole.md)
- [Internals](https://github.com/yiisoft/yii-runner-swoole/blob/master/docs/internals.md)
- [Running tests](https://github.com/yiisoft/yii-runner-swoole/blob/master/docs/internals.md#unit-testing)
- [Contributing](https://github.com/yiisoft/yii-runner-swoole/blob/master/.github/CONTRIBUTING.md)

If you need help or have a question, the [Yii Forum](https://forum.yiiframework.com/c/yii-3-0/63) is a good place
for that. You may also check out other [Yii Community Resources](https://www.yiiframework.com/community).

## Credits

Thanks to [Razon Yang](https://github.com/razonyang), author of the earlier
[Yii Swoole runner](https://github.com/razonyang/yii-runner-swoole) and
[PSR-7 adapter for Swoole](https://github.com/razonyang/psr7-swoole). His work inspired the cookie header
reconstruction, reason phrase handling, and separate response emitter.

## License

The Yii Framework Swoole Runner is free software. It is released under the terms of the BSD License.
Please see [`LICENSE`](./LICENSE.md) for more information.

Maintained by [Yii Software](https://www.yiiframework.com/).

## Support the project

[![Open Collective](https://img.shields.io/badge/Open%20Collective-sponsor-7eadf1?logo=open%20collective&logoColor=7eadf1&labelColor=555555)](https://opencollective.com/yiisoft)

## Follow updates

[![Official website](https://img.shields.io/badge/Powered_by-Yii_Framework-green.svg?style=flat)](https://www.yiiframework.com/)
[![Twitter](https://img.shields.io/badge/twitter-follow-1DA1F2?logo=twitter&logoColor=1DA1F2&labelColor=555555?style=flat)](https://twitter.com/yiiframework)
[![Telegram](https://img.shields.io/badge/telegram-join-1DA1F2?style=flat&logo=telegram)](https://t.me/yii3en)
[![Facebook](https://img.shields.io/badge/facebook-join-1DA1F2?style=flat&logo=facebook&logoColor=ffffff)](https://www.facebook.com/groups/yiitalk)
[![Slack](https://img.shields.io/badge/slack-join-1DA1F2?style=flat&logo=slack)](https://yiiframework.com/go/slack)
