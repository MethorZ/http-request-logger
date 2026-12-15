<?php

declare(strict_types=1);

namespace MethorZ\RequestLogger\Middleware;

use MethorZ\RequestLogger\Logger\PerformanceLogger;
use MethorZ\RequestLogger\Processor\RequestIdProcessor;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_filter;
use function array_map;
use function explode;
use function implode;
use function method_exists;
use function microtime;
use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function sprintf;
use function strpos;
use function substr;
use function trim;

/**
 * PSR-15 middleware for automatic request logging with performance tracking
 *
 * Features:
 * - Assigns unique request ID to each request
 * - Logs request start/end with performance metrics
 * - Logs exceptions with request context
 * - Adds request ID to response header (not possible when the handler throws:
 *   an exception carries no response, so the ID is only in the logs then)
 * - Resets a shared RequestIdProcessor per request and clears it afterwards
 *
 * Privacy defaults:
 * - Logged URIs never contain userinfo (user:password@) or fragments, and
 *   every query parameter value is replaced with "REDACTED" (names are kept;
 *   entries without a value, or with only "=" padding, are redacted whole)
 * - Exception messages are only logged when $logExceptionMessage is true,
 *   because they often contain personal data (e.g. emails in SQL errors)
 * - Path parameter values (";jsessionid=abc" becomes ";jsessionid=REDACTED") are
 *   always redacted; names are kept
 * - The rest of the URI path is logged as it is, unless $redactPathPatterns is set: every
 *   match of these PCRE patterns in the path is replaced with "REDACTED"
 *   (e.g. '#(?<=/reset/)[^/]+#' for /password/reset/<token>)
 *
 * Usage:
 * ```php
 * $app->pipe(new LoggingMiddleware($logger));
 * ```
 */
final readonly class LoggingMiddleware implements MiddlewareInterface
{
    private const string REDACTED = 'REDACTED';

    private PerformanceLogger $perfLogger;

    /**
     * @param list<string> $redactPathPatterns PCRE patterns; each match in the URI path is logged as "REDACTED"
     *
     * @throws InvalidArgumentException When a path redaction pattern is not a valid regular expression
     */
    public function __construct(
        private LoggerInterface $logger,
        private ?RequestIdProcessor $requestIdProcessor = null,
        private bool $addRequestIdHeader = true,
        private bool $logExceptionMessage = false,
        private array $redactPathPatterns = [],
    ) {
        foreach ($redactPathPatterns as $pattern) {
            // The warning of an invalid pattern is turned into an exception below
            if (@preg_match($pattern, '') === false) {
                throw new InvalidArgumentException(
                    sprintf('Invalid path redaction pattern "%s": %s', $pattern, preg_last_error_msg()),
                );
            }
        }

        $this->perfLogger = new PerformanceLogger($logger);
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        // A shared processor must never carry an ID over from another request
        $processor = $this->requestIdProcessor ?? new RequestIdProcessor();
        $requestId = $processor->reset();

        // Add processor to logger if using Monolog
        if (method_exists($this->logger, 'pushProcessor')) {
            $this->logger->pushProcessor($processor);
        }

        $uri = $this->sanitizeUri($request->getUri());

        // Log request start
        $startTime = microtime(true);
        $this->logger->info('Request started', [
            'method' => $request->getMethod(),
            'uri' => $uri,
            'request_id' => $requestId,
        ]);

        try {
            // Process request
            $response = $handler->handle($request);

            // Log successful completion
            $this->perfLogger->logRequest($startTime, [
                'method' => $request->getMethod(),
                'uri' => $uri,
                'status' => $response->getStatusCode(),
                'request_id' => $requestId,
            ]);

            // Add request ID to response header
            if ($this->addRequestIdHeader) {
                $response = $response->withHeader('X-Request-ID', $requestId);
            }

            return $response;
        } catch (Throwable $e) {
            // Log error; the message is opt-in because it may contain personal data
            $context = [
                'method' => $request->getMethod(),
                'uri' => $uri,
                'exception_class' => $e::class,
                'request_id' => $requestId,
            ];

            if ($this->logExceptionMessage) {
                $context['exception'] = $e->getMessage();
            }

            $this->logger->error('Request failed with exception', $context);

            // Re-throw exception
            throw $e;
        } finally {
            // Remove processor if using Monolog
            if (method_exists($this->logger, 'popProcessor')) {
                $this->logger->popProcessor();
            }

            $processor->clear();
        }
    }

    /**
     * Strip userinfo and fragment, redact configured path parts and every query parameter value
     */
    private function sanitizeUri(UriInterface $uri): string
    {
        $query = $uri->getQuery();
        $sanitized = (string) $uri
            ->withUserInfo('')
            ->withQuery('')
            ->withFragment('')
            ->withPath($this->redactPath($uri->getPath()));

        if ($query === '') {
            return $sanitized;
        }

        $pairs = array_filter(explode('&', $query), static fn(string $pair): bool => $pair !== '');
        $redacted = array_map(self::redactQueryPair(...), $pairs);

        return $sanitized . '?' . implode('&', $redacted);
    }

    /**
     * Replace every match of the configured patterns; fails closed by
     * redacting the whole path when a pattern cannot be applied
     */
    private function redactPath(string $path): string
    {
        // Path parameters (";jsessionid=...") often carry session identifiers
        $path = preg_replace('/;([^\/;?=]*)=[^\/;?]+/', ';$1=' . self::REDACTED, $path) ?? '/' . self::REDACTED;

        if ($this->redactPathPatterns === []) {
            return $path;
        }

        return preg_replace($this->redactPathPatterns, self::REDACTED, $path) ?? '/' . self::REDACTED;
    }

    /**
     * Keep the parameter name and redact its value. The whole entry is
     * redacted when it cannot be told apart from a bare secret: entries
     * without "=" (e.g. "?TOKEN") and entries whose value is empty or only
     * "=" characters (e.g. base64 padding in "?dG9rZW4==").
     */
    private static function redactQueryPair(string $pair): string
    {
        $separator = strpos($pair, '=');

        if ($separator === false) {
            return self::REDACTED;
        }

        $value = substr($pair, $separator + 1);

        if (trim($value, '=') === '') {
            return self::REDACTED;
        }

        return substr($pair, 0, $separator) . '=' . self::REDACTED;
    }
}
