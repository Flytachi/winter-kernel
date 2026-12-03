<?php

declare(strict_types=1);

namespace Flytachi\Winter\Kernel\Tests\Integration\Cli;

use Flytachi\Winter\Kernel\Tests\Integration\Fixtures\MysqlTestDbConfig;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class MysqlDbReinitTest extends DbReinitTestCase
{
    protected static function driverFlavour(): string
    {
        return 'mysql';
    }

    protected static function configClass(): string
    {
        return MysqlTestDbConfig::class;
    }
}
