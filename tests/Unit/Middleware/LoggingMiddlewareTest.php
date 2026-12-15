<?php

declare(strict_types=1);

namespace MethorZ\RequestLogger\Tests\Unit\Middleware;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use MethorZ\RequestLogger\Middleware\LoggingMiddleware;
use MethorZ\RequestLogger\Processor\RequestIdProcessor;
use MethorZ\RequestLogger\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

final class LoggingMiddlewareTest extends TestCase
{
    public function testLogsRequestStartAndEnd(): void
    {
        $mockLogger = $this->createMock(LoggerInterface::class);
        $mockLogger->expects($this->exactly(2))
            ->method('info');

        $middleware = new LoggingMiddleware($mockLogger);

        $request = new ServerRequest('GET', '/test');
        $handler = $this->createMockHandler(new Response());

        $response = $middleware->process($request, $handler);

        $this->assertInstanceOf(ResponseInterface::class, $response);
    }

    public function testAddsRequestIdToResponseHeader(): void
    {
        $mockLogger = $this->createStub(LoggerInterface::class);
        $middleware = new LoggingMiddleware($mockLogger);

        $request = new ServerRequest('GET', '/test');
        $handler = $this->createMockHandler(new Response());

        $response = $middleware->process($request, $handler);

        $this->assertTrue($response->hasHeader('X-Request-ID'));
        $this->assertNotEmpty($response->getHeaderLine('X-Request-ID'));
    }

    public function testDoesNotAddRequestIdHeaderWhenDisabled(): void
    {
        $mockLogger = $this->createStub(LoggerInterface::class);
        $middleware = new LoggingMiddleware($mockLogger, null, false);

        $request = new ServerRequest('GET', '/test');
        $handler = $this->createMockHandler(new Response());

        $response = $middleware->process($request, $handler);

        $this->assertFalse($response->hasHeader('X-Request-ID'));
    }

    public function testLogsExceptionWhenHandlerThrows(): void
    {
        $mockLogger = $this->createMock(LoggerInterface::class);
        $mockLogger->expects($this->once())
            ->method('error')
            ->with(
                'Request failed with exception',
                $this->callback(function (array $context): bool {
                    $this->assertArrayHasKey('exception_class', $context);
                    $this->assertArrayHasKey('request_id', $context);

                    return true;
                }),
            );

        $middleware = new LoggingMiddleware($mockLogger);

        $request = new ServerRequest('GET', '/test');
        $handler = $this->createThrowingHandler();

        $this->expectException(\RuntimeException::class);

        $middleware->process($request, $handler);
    }

    public function testLogsRequestMethodAndUri(): void
    {
        $mockLogger = $this->createMock(LoggerInterface::class);
        $mockLogger->expects($this->exactly(2))
            ->method('info')
            ->willReturnCallback(function (string $message, array $context): void {
                if ($message === 'Request started') {
                    $this->assertArrayHasKey('method', $context);
                    $this->assertArrayHasKey('uri', $context);
                    $this->assertSame('POST', $context['method']);
                    $this->assertStringContainsString('/api/test', $context['uri']);
                }
            });

        $middleware = new LoggingMiddleware($mockLogger);

        $request = new ServerRequest('POST', '/api/test');
        $handler = $this->createMockHandler(new Response());

        $middleware->process($request, $handler);
    }

    public function testSharedProcessorGetsFreshRequestIdPerRequest(): void
    {
        $logger = new RecordingLogger();
        $processor = new RequestIdProcessor();
        $middleware = new LoggingMiddleware($logger, $processor);

        $first = $middleware->process(new ServerRequest('GET', '/a'), $this->createMockHandler(new Response()));
        $second = $middleware->process(new ServerRequest('GET', '/b'), $this->createMockHandler(new Response()));

        $this->assertNotSame($first->getHeaderLine('X-Request-ID'), $second->getHeaderLine('X-Request-ID'));
        $this->assertNotSame(
            $logger->records[0]['context']['request_id'],
            $logger->records[2]['context']['request_id'],
        );
    }

    public function testSharedProcessorIsClearedAfterRequest(): void
    {
        $processor = new RequestIdProcessor();
        $middleware = new LoggingMiddleware(new RecordingLogger(), $processor);

        $response = $middleware->process(new ServerRequest('GET', '/a'), $this->createMockHandler(new Response()));

        $this->assertNotSame($response->getHeaderLine('X-Request-ID'), $processor->getRequestId());
    }

    public function testSharedProcessorIsClearedWhenHandlerThrows(): void
    {
        $processor = new RequestIdProcessor('stale');
        $middleware = new LoggingMiddleware(new RecordingLogger(), $processor);

        try {
            $middleware->process(new ServerRequest('GET', '/a'), $this->createThrowingHandler());
            $this->fail('Expected exception was not rethrown');
        } catch (\RuntimeException) {
        }

        $this->assertNotSame('stale', $processor->getRequestId());
    }

    public function testRedactsPathParameterValues(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger);

        $request = new ServerRequest('GET', '/app;jsessionid=ABC123/page;v=2;flag?x=1');
        $middleware->process($request, $this->createMockHandler(new Response()));

        $expected = '/app;jsessionid=REDACTED/page;v=REDACTED;flag?x=REDACTED';
        $this->assertSame($expected, $logger->contextOf('Request started')['uri']);
    }

    public function testRedactsUserInfoAndQueryValuesFromLoggedUri(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger);

        $request = new ServerRequest('GET', 'https://admin:s3cret@example.com:8443/reset?token=abc123&page=2#top');
        $middleware->process($request, $this->createMockHandler(new Response()));

        $expected = 'https://example.com:8443/reset?token=REDACTED&page=REDACTED';
        $this->assertSame($expected, $logger->contextOf('Request started')['uri']);
        $this->assertSame($expected, $logger->contextOf('Request completed')['uri']);
    }

    public function testRedactsUriInExceptionLog(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger);

        $request = new ServerRequest('POST', 'https://user:pass@example.com/api?api_key=k3y');

        try {
            $middleware->process($request, $this->createThrowingHandler());
            $this->fail('Expected exception was not rethrown');
        } catch (\RuntimeException) {
        }

        $this->assertSame(
            'https://example.com/api?api_key=REDACTED',
            $logger->contextOf('Request failed with exception')['uri'],
        );
    }

    public function testRedactsWholeQueryEntryWithoutValueAndSkipsEmptyPairs(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger);

        $request = new ServerRequest('GET', '/reset?SECRETTOKEN&&q=secret');
        $middleware->process($request, $this->createMockHandler(new Response()));

        $this->assertSame('/reset?REDACTED&q=REDACTED', $logger->contextOf('Request started')['uri']);
    }

    public function testRedactsWholeQueryEntryWhenValueIsOnlyPaddingOrEmpty(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger);

        $request = new ServerRequest('GET', '/reset?abc==&dGVzdA=&empty=&page=2');
        $middleware->process($request, $this->createMockHandler(new Response()));

        $this->assertSame(
            '/reset?REDACTED&REDACTED&REDACTED&page=REDACTED',
            $logger->contextOf('Request started')['uri'],
        );
    }

    public function testLogsPathUnchangedWithoutRedactionPatterns(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger);

        $request = new ServerRequest('GET', '/password/reset/abc123');
        $middleware->process($request, $this->createMockHandler(new Response()));

        $this->assertSame('/password/reset/abc123', $logger->contextOf('Request started')['uri']);
    }

    public function testRedactsPathSegmentsMatchingConfiguredPatterns(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware(
            $logger,
            redactPathPatterns: ['#(?<=/reset/)[^/]+#', '#(?<=/invite/)[^/]+#'],
        );

        $request = new ServerRequest('GET', 'https://example.com/password/reset/abc123/confirm?x=1');
        $middleware->process($request, $this->createMockHandler(new Response()));

        $expected = 'https://example.com/password/reset/REDACTED/confirm?x=REDACTED';
        $this->assertSame($expected, $logger->contextOf('Request started')['uri']);
        $this->assertSame($expected, $logger->contextOf('Request completed')['uri']);
    }

    public function testRedactsPathInExceptionLog(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger, redactPathPatterns: ['#(?<=/invite/)[^/]+#']);

        try {
            $middleware->process(new ServerRequest('GET', '/invite/t0ken'), $this->createThrowingHandler());
            $this->fail('Expected exception was not rethrown');
        } catch (\RuntimeException) {
        }

        $this->assertSame('/invite/REDACTED', $logger->contextOf('Request failed with exception')['uri']);
    }

    public function testRejectsInvalidPathRedactionPattern(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid path redaction pattern "#unclosed"');

        new LoggingMiddleware(new RecordingLogger(), redactPathPatterns: ['#unclosed']);
    }

    public function testNeverLogsUriFragment(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger);

        $request = new ServerRequest('GET', 'https://example.com/callback#access_token=fragsecret');

        try {
            $middleware->process($request, $this->createThrowingHandler());
            $this->fail('Expected exception was not rethrown');
        } catch (\RuntimeException) {
        }

        $this->assertNotEmpty($logger->records);
        foreach ($logger->records as $record) {
            $this->assertIsString($record['context']['uri']);
            $this->assertSame('https://example.com/callback', $record['context']['uri']);
        }
    }

    public function testLogsUriWithoutQueryUnchanged(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger);

        $request = new ServerRequest('GET', 'https://example.com/api/users');
        $middleware->process($request, $this->createMockHandler(new Response()));

        $this->assertSame('https://example.com/api/users', $logger->contextOf('Request started')['uri']);
    }

    public function testOmitsExceptionMessageByDefault(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger);

        try {
            $middleware->process(new ServerRequest('GET', '/test'), $this->createThrowingHandler());
            $this->fail('Expected exception was not rethrown');
        } catch (\RuntimeException) {
        }

        $context = $logger->contextOf('Request failed with exception');
        $this->assertArrayNotHasKey('exception', $context);
        $this->assertSame(\RuntimeException::class, $context['exception_class']);
    }

    public function testLogsExceptionMessageWhenEnabled(): void
    {
        $logger = new RecordingLogger();
        $middleware = new LoggingMiddleware($logger, logExceptionMessage: true);

        try {
            $middleware->process(new ServerRequest('GET', '/test'), $this->createThrowingHandler());
            $this->fail('Expected exception was not rethrown');
        } catch (\RuntimeException) {
        }

        $this->assertSame('Test exception', $logger->contextOf('Request failed with exception')['exception']);
    }

    private function createMockHandler(ResponseInterface $response): RequestHandlerInterface
    {
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')
            ->willReturn($response);

        return $handler;
    }

    private function createThrowingHandler(): RequestHandlerInterface
    {
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')
            ->willThrowException(new \RuntimeException('Test exception'));

        return $handler;
    }
}
