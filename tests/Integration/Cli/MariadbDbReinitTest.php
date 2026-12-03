<?php

declare(strict_types=1);

namespace Flytachi\Winter\Kernel\Tests\Integration\Cli;

use Flytachi\Winter\Kernel\Tests\Integration\Fixtures\MariadbTestDbConfig;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class MariadbDbReinitTest extends DbReinitTestCase
{
    protected static function driverFlavour(): string
    {
        return 'mariadb';
    }

    protected static function configClass(): string
    {
        return MariadbTestDbConfig::class;
    }
}
