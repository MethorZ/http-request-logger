<?php

declare(strict_types=1);

namespace MethorZ\RequestLogger\Integration\Mezzio;

use MethorZ\RequestLogger\Middleware\LoggingMiddleware;
use InvalidArgumentException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function array_is_list;
use function get_debug_type;
use function is_array;
use function is_bool;
use function is_string;
use function sprintf;

/**
 * Mezzio/Laminas ServiceManager factory for LoggingMiddleware
 *
 * Reads configuration from 'request_logging' key in container config.
 * Provides sensible defaults for zero-config usage. Option types are checked
 * strictly (a string "false" is rejected, not treated as true).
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
    /**
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException When the configuration has the wrong types or a pattern is invalid
     */
    public function __invoke(ContainerInterface $container): LoggingMiddleware
    {
        // Use the application's logger; fall back to NullLogger when none is registered
        $logger = $container->has(LoggerInterface::class)
            ? $container->get(LoggerInterface::class)
            : new NullLogger();

        if (!$logger instanceof LoggerInterface) {
            $type = get_debug_type($logger);
            $message = sprintf('Service "%s" must be a PSR-3 logger, %s given.', LoggerInterface::class, $type);

            throw new InvalidArgumentException($message);
        }

        // Read configuration from container (if available)
        $config = $container->has('config') ? $container->get('config') : [];
        $loggingConfig = is_array($config) ? ($config['request_logging'] ?? []) : [];

        if (!is_array($loggingConfig)) {
            throw new InvalidArgumentException(
                sprintf('Config "request_logging" must be an array, %s given.', get_debug_type($loggingConfig)),
            );
        }

        // Extract configuration with sensible defaults; types are checked strictly
        $addRequestIdHeader = self::boolOption($loggingConfig, 'add_request_id_header', true);
        $logExceptionMessage = self::boolOption($loggingConfig, 'log_exception_message', false);
        $redactPathPatterns = self::stringListOption($loggingConfig, 'redact_path_patterns');

        return new LoggingMiddleware(
            logger: $logger,
            addRequestIdHeader: $addRequestIdHeader,
            logExceptionMessage: $logExceptionMessage,
            redactPathPatterns: $redactPathPatterns,
        );
    }

    /**
     * @param array<mixed> $config
     *
     * @throws InvalidArgumentException When the value is set but not a boolean
     */
    private static function boolOption(array $config, string $key, bool $default): bool
    {
        $value = $config[$key] ?? $default;

        if (!is_bool($value)) {
            throw new InvalidArgumentException(
                sprintf('Config "request_logging.%s" must be a boolean, %s given.', $key, get_debug_type($value)),
            );
        }

        return $value;
    }

    /**
     * @param array<mixed> $config
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException When the value is set but not a list of strings
     */
    private static function stringListOption(array $config, string $key): array
    {
        $value = $config[$key] ?? [];

        if (!is_array($value) || !array_is_list($value)) {
            $type = get_debug_type($value);
            $message = sprintf('Config "request_logging.%s" must be a list of strings, %s given.', $key, $type);

            throw new InvalidArgumentException($message);
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                $type = get_debug_type($item);
                $message = sprintf('Config "request_logging.%s" must contain only strings, %s found.', $key, $type);

                throw new InvalidArgumentException($message);
            }
        }

        return $value;
    }
}
