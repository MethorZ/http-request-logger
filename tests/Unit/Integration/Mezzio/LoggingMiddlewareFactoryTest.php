<?php

declare(strict_types=1);

namespace MethorZ\RequestLogger\Tests\Unit\Integration\Mezzio;

use MethorZ\RequestLogger\Integration\Mezzio\LoggingMiddlewareFactory;
use MethorZ\RequestLogger\Tests\Support\RecordingLogger;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

use function array_key_exists;

final class LoggingMiddlewareFactoryTest extends TestCase
{
    public function testFallsBackToNullLoggerWhenContainerHasNoLogger(): void
    {
        $middleware = (new LoggingMiddlewareFactory())($this->container([]));

        $response = $middleware->process(new ServerRequest('GET', '/'), $this->handler());

        $this->assertSame(204, $response->getStatusCode());
        $this->assertTrue($response->hasHeader('X-Request-ID'));
    }

    public function testUsesApplicationLoggerFromContainer(): void
    {
        $logger = new RecordingLogger();
        $middleware = (new LoggingMiddlewareFactory())($this->container([LoggerInterface::class => $logger]));

        $middleware->process(new ServerRequest('GET', '/'), $this->handler());

        $this->assertNotEmpty($logger->records);
    }

    public function testOmitsExceptionMessageByDefault(): void
    {
        $logger = new RecordingLogger();
        $middleware = (new LoggingMiddlewareFactory())($this->container([LoggerInterface::class => $logger]));

        $this->processFailingRequest($middleware);

        $this->assertArrayNotHasKey('exception', $logger->contextOf('Request failed with exception'));
    }

    public function testEnablesExceptionMessageLoggingFromConfig(): void
    {
        $logger = new RecordingLogger();
        $middleware = (new LoggingMiddlewareFactory())($this->container([
            LoggerInterface::class => $logger,
            'config' => ['request_logging' => ['log_exception_message' => true]],
        ]));

        $this->processFailingRequest($middleware);

        $this->assertSame('boom', $logger->contextOf('Request failed with exception')['exception']);
    }

    public function testAppliesPathRedactionPatternsFromConfig(): void
    {
        $logger = new RecordingLogger();
        $middleware = (new LoggingMiddlewareFactory())($this->container([
            LoggerInterface::class => $logger,
            'config' => ['request_logging' => ['redact_path_patterns' => ['#(?<=/reset/)[^/]+#']]],
        ]));

        $middleware->process(new ServerRequest('GET', '/reset/abc123'), $this->handler());

        $this->assertSame('/reset/REDACTED', $logger->contextOf('Request started')['uri']);
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalidConfigProvider')]
    public function testRejectsInvalidConfigTypes(array $config, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new LoggingMiddlewareFactory())($this->container(['config' => ['request_logging' => $config]]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidConfigProvider(): iterable
    {
        yield 'string false for header flag' => [['add_request_id_header' => 'false'], 'add_request_id_header'];
        yield 'int for exception flag' => [['log_exception_message' => 1], 'log_exception_message'];
        yield 'string patterns' => [['redact_path_patterns' => '#x#'], 'redact_path_patterns'];
        yield 'non-string pattern' => [['redact_path_patterns' => [42]], 'redact_path_patterns'];
    }

    public function testRejectsNonArrayRequestLoggingConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('request_logging');

        (new LoggingMiddlewareFactory())($this->container(['config' => ['request_logging' => 'on']]));
    }

    public function testRejectsInvalidRedactionPatternFromConfig(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new LoggingMiddlewareFactory())($this->container([
            'config' => ['request_logging' => ['redact_path_patterns' => ['not a pattern']]],
        ]));
    }

    public function testAcceptsExplicitBooleanConfig(): void
    {
        $middleware = (new LoggingMiddlewareFactory())($this->container([
            'config' => ['request_logging' => ['add_request_id_header' => false]],
        ]));

        $response = $middleware->process(new ServerRequest('GET', '/'), $this->handler());

        $this->assertFalse($response->hasHeader('X-Request-ID'));
    }

    private function processFailingRequest(MiddlewareInterface $middleware): void
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('boom');
            }
        };

        try {
            $middleware->process(new ServerRequest('GET', '/'), $handler);
            $this->fail('Expected exception was not rethrown');
        } catch (RuntimeException) {
        }
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(204);
            }
        };
    }

    /**
     * @param array<string, mixed> $services
     */
    private function container(array $services): ContainerInterface
    {
        return new class ($services) implements ContainerInterface {
            /**
             * @param array<string, mixed> $services
             */
            public function __construct(private readonly array $services)
            {
            }

            public function get(string $id): mixed
            {
                if (!array_key_exists($id, $this->services)) {
                    $message = "Service {$id} not found";

                    throw new class ($message) extends RuntimeException implements NotFoundExceptionInterface {
                    };
                }

                return $this->services[$id];
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->services);
            }
        };
    }
}
