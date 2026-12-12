<?php

declare(strict_types=1);

namespace Yiisoft\Yii\Runner\Swoole\Tests\Support;

use HttpSoft\Message\ServerRequestFactory;
use HttpSoft\Message\StreamFactory;
use HttpSoft\Message\UploadedFileFactory;
use HttpSoft\Message\UriFactory;
use Psr\Http\Message\UriFactoryInterface;
use Yiisoft\Yii\Runner\Swoole\Internal\RequestConverter;

final class RequestConverterFactory
{
    public static function create(
        UriFactoryInterface $uriFactory = new UriFactory(),
        array $securePorts = [],
        bool $parseFiles = false,
    ): RequestConverter {
        return new RequestConverter(
            new ServerRequestFactory(),
            $uriFactory,
            new UploadedFileFactory(),
            new StreamFactory(),
            $securePorts,
            $parseFiles,
        );
    }
}
