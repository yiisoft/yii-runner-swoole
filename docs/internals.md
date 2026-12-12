# Internals

## Unit testing

The [PHPUnit](https://phpunit.de/) suite starts a native Swoole server on a temporary loopback port.
It requires PHP OpenSSL and zlib, Swoole with TLS and gzip support, and an enabled `proc_open()` function.
Use Swoole 6.3 or later to include the HTTP/2 tests over TLS. The startup checks for older versions
run on every supported version.

From the package root, run the following command.

```shell
./vendor/bin/phpunit
```

With PCOV or Xdebug enabled, add `--coverage-text` to see line, method, and class coverage.

## Mutation testing

The package tests are checked with [Infection](https://infection.github.io/) mutation framework. To run it:

```shell
./vendor/bin/infection --min-msi=100 --min-covered-msi=100
```

## Static analysis

The code is statically analyzed with [Psalm](https://psalm.dev/). To run static analysis:

```shell
./vendor/bin/psalm --stats --show-info=true
```

Psalm checks the package at level 1. The declarations in `stubs/swoole.php` describe native types that
PHP reflection and Psalm's built-in signatures do not fully expose. Keep them in sync with supported Swoole versions.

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
