<?php

declare(strict_types=1);

namespace MethorZ\RequestLogger\Tests\Unit\Integration\Mezzio;

use MethorZ\RequestLogger\Integration\Mezzio\ConfigProvider;
use MethorZ\RequestLogger\Integration\Mezzio\LoggingMiddlewareFactory;
use MethorZ\RequestLogger\Middleware\LoggingMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ConfigProviderTest extends TestCase
{
    public function testRegistersOnlyTheMiddlewareFactory(): void
    {
        $dependencies = (new ConfigProvider())->getDependencies();

        $this->assertSame(
            [LoggingMiddleware::class => LoggingMiddlewareFactory::class],
            $dependencies['factories'],
        );
    }

    public function testDoesNotRegisterALoggerThatCouldOverrideTheApplicationLogger(): void
    {
        $config = (new ConfigProvider())();

        $this->assertIsArray($config['dependencies']);
        foreach ($config['dependencies'] as $services) {
            $this->assertIsArray($services);
            $this->assertArrayNotHasKey(LoggerInterface::class, $services);
        }
    }
}
