<?php

declare(strict_types=1);

namespace MethorZ\RequestLogger\Processor;

use Monolog\LogRecord;

use function bin2hex;
use function random_bytes;

/**
 * Adds a unique request ID to all log records
 *
 * The request ID persists for the lifetime of the current request,
 * allowing you to correlate all logs from a single request.
 *
 * A processor instance is mutable and may be shared across requests (for
 * example when it is registered in a DI container). LoggingMiddleware calls
 * reset() when a request starts and clear() when it ends, so no ID is ever
 * reused. Outside the middleware, call reset() yourself once per request.
 *
 * Monolog is optional, so this class must stay loadable without it: it is
 * passed to Logger::pushProcessor() as a callable instead of implementing
 * Monolog\Processor\ProcessorInterface.
 *
 * Usage with Monolog:
 * ```php
 * $logger->pushProcessor(new RequestIdProcessor());
 * ```
 */
final class RequestIdProcessor
{
    private ?string $requestId;

    /**
     * @param string|null $requestId Optional custom request ID (auto-generated if null)
     */
    public function __construct(?string $requestId = null)
    {
        $this->requestId = $requestId;
    }

    /**
     * @param LogRecord $record
     * @return LogRecord
     */
    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra['request_id'] = $this->getRequestId();

        return $record;
    }

    /**
     * Get the current request ID (generated on first access when none is set)
     */
    public function getRequestId(): string
    {
        return $this->requestId ??= $this->generateRequestId();
    }

    /**
     * Start a new request: use the given ID or generate a fresh one
     *
     * @return string The new request ID
     */
    public function reset(?string $requestId = null): string
    {
        return $this->requestId = $requestId ?? $this->generateRequestId();
    }

    /**
     * End the current request: the next getRequestId() call generates a new ID
     */
    public function clear(): void
    {
        $this->requestId = null;
    }

    /**
     * Generate an unpredictable request ID (128 random bits)
     */
    private function generateRequestId(): string
    {
        return 'req_' . bin2hex(random_bytes(16));
    }
}
