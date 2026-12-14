<?php

declare(strict_types=1);

namespace MethorZ\RequestLogger\Integration\Mezzio;

use MethorZ\RequestLogger\Middleware\LoggingMiddleware;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Mezzio/Laminas ServiceManager factory for LoggingMiddleware
 *
 * Reads configuration from 'request_logging' key in container config.
 * Provides sensible defaults for zero-config usage.
 *
 * NOTE: This is a Mezzio-specific integration. For other frameworks,
 * you can manually instantiate LoggingMiddleware with your desired configuration.
 *
 * Configuration example (config/autoload/request-logging.global.php):
 * ```php
 * return [
 *     'request_logging' => [
 *         'add_request_id_header' => true,
 *         // Opt-in: exception messages may contain personal data
 *         'log_exception_message' => false,
 *         // Opt-in: PCRE patterns; each match in the URI path is logged as "REDACTED"
 *         'redact_path_patterns' => ['#(?<=/reset/)[^/]+#'],
 *     ],
 * ];
 * ```
 */
final class LoggingMiddlewareFactory
{
    public function __invoke(ContainerInterface $container): LoggingMiddleware
    {
        // Use the application's logger; fall back to NullLogger when none is registered
        $logger = $container->has(LoggerInterface::class)
            ? $container->get(LoggerInterface::class)
            : new NullLogger();

        // Read configuration from container (if available)
        $config = $container->has('config') ? $container->get('config') : [];

        /**
         * @var array{
         *     add_request_id_header?: bool,
         *     log_exception_message?: bool,
         *     redact_path_patterns?: list<string>,
         * } $loggingConfig
         */
        $loggingConfig = $config['request_logging'] ?? [];

        // Extract configuration with sensible defaults
        $addRequestIdHeader = $loggingConfig['add_request_id_header'] ?? true;
        $logExceptionMessage = $loggingConfig['log_exception_message'] ?? false;
        $redactPathPatterns = $loggingConfig['redact_path_patterns'] ?? [];

        return new LoggingMiddleware(
            logger: $logger,
            addRequestIdHeader: $addRequestIdHeader,
            logExceptionMessage: $logExceptionMessage,
            redactPathPatterns: $redactPathPatterns,
        );
    }
}
