# Internals

## Unit testing

The [PHPUnit](https://phpunit.de/) suite starts a native Swoole server on a temporary loopback port.
It requires PHP OpenSSL and zlib, Swoole with TLS and gzip support, and an enabled `proc_open()` function.
Run the suite with Swoole 6.2 to exercise the HTTP/2 startup guard and with Swoole 6.3 or later to exercise
HTTP/2 over TLS. Each run skips the cases that require the other extension version.

From the package root, run the following command.

```shell
./vendor/bin/phpunit
```

## Mutation testing

The package tests are checked with [Infection](https://infection.github.io/) mutation framework. To run it:

```shell
./vendor/bin/infection
```

## Static analysis

The code is statically analyzed with [Psalm](https://psalm.dev/). To run static analysis:

```shell
./vendor/bin/psalm
```

## Code style

Use [Rector](https://github.com/rectorphp/rector) to make codebase follow some specific rules or
use either newest or any specific version of PHP:

```shell
./vendor/bin/rector
```

## Dependencies

Use [Composer Dependency Analyser](https://github.com/shipmonk-rnd/composer-dependency-analyser) to detect unknown,
shadow, and unused [Composer](https://getcomposer.org) dependencies:

```shell
./vendor/bin/composer-dependency-analyser
```
