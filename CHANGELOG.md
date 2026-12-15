# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.4.1] - 2026-12-15

### Changed

- Copyright holder in LICENSE is now MethorZ.

## [1.4.0] - 2026-12-15

### Fixed
- A `RequestIdProcessor` shared across requests (for example from a DI container in a long-running worker) no longer stamps every request with the same ID: `LoggingMiddleware` calls the new `reset()` when a request starts and `clear()` when it ends, also when the handler throws.
- Path parameter values (for example `;jsessionid=...`) are replaced with `REDACTED` in the logged `uri`; names are kept.
- `LoggingMiddlewareFactory` checks the `request_logging` options strictly: flags must be booleans (the string `"false"` used to be truthy) and `redact_path_patterns` must be a list of strings, otherwise an `InvalidArgumentException` is thrown. A logger service that is not a PSR-3 logger is rejected the same way.
- README: removed the example that registered the request ID processor twice, documented the per-request reset and that `X-Request-ID` cannot be added when the handler throws.

### Changed
- Request IDs are generated with `random_bytes()` (`req_` plus 32 hex characters) instead of `uniqid()`.
- Behaviour change: an ID passed to the `RequestIdProcessor` constructor is replaced by a fresh one when the processor is handed to `LoggingMiddleware`.
- `psr/container` is a runtime requirement (`^1.1 || ^2.0`) because the Mezzio factory uses it; `monolog/monolog` is in sorted position in `require-dev`.
- Removed `phpstan-baseline.neon` (the factory now narrows config and logger types), added `failOnDeprecation` and `failOnNotice` to `phpunit.xml.dist`, aligned the PHPUnit schema to 13.5, and added `.env` and `.idea` handling to `.gitignore`.
- CI: added a lowest-dependencies job and content-based Composer cache keys.

### Added
- `RequestIdProcessor::reset()` and `RequestIdProcessor::clear()`.

## [1.3.0] - 2026-12-14

### Security
- `LoggingMiddleware` no longer logs the full request URI. Userinfo (`user:password@`) and the fragment are removed, and every query parameter value is replaced with `REDACTED` (parameter names are kept; entries without a value or with only `=` padding, such as `?TOKEN` or `?dG9rZW4==`, are replaced as a whole), so reset tokens, API keys and credentials no longer reach the logs in plaintext. Values in the URI path are logged unless path redaction is configured (see Added).
- `LoggingMiddleware` no longer logs exception messages by default, because they can contain personal data (for example email addresses in database duplicate-key errors). Enable them with the new `logExceptionMessage` constructor argument or the `request_logging.log_exception_message` config key.
- The Mezzio `ConfigProvider` no longer registers `Psr\Log\LoggerInterface` as a `NullLogger`, which could override the application's logger depending on config order. `LoggingMiddlewareFactory` still falls back to a `NullLogger` when no logger is registered.

### Added
- Opt-in URI path redaction: the `redactPathPatterns` constructor argument of `LoggingMiddleware` (or the `request_logging.redact_path_patterns` config key) takes PCRE patterns, and every match in the logged path is replaced with `REDACTED`, for example `'#(?<=/reset/)[^/]+#'` for `/password/reset/<token>`. An invalid pattern throws `InvalidArgumentException` when the middleware is created.
- Dependabot configuration for Composer and GitHub Actions updates (weekly).

### Changed
- Behaviour change: the `uri` log field contains the redacted URI, and the `exception` field of "Request failed with exception" is omitted unless message logging is enabled.
- Behaviour change: applications that relied on this package's `LoggerInterface` service must register their own logger.
- PHP requirement raised to `~8.4.28 || ~8.5.13 || ~8.6.0` (8.4.28 and 8.5.13 are security releases). PHP 8.6 is now supported.
- Updated development dependencies: phpunit/phpunit ^13.5, phpstan/phpstan ^2.4, slevomat/coding-standard ^8.32, squizlabs/php_codesniffer ^4.0.4, monolog/monolog ^3.13, nyholm/psr7 ^1.8.2 (older releases emit PHP 8.4 deprecations).

## [1.2.1] - 2026-10-22

### Fixed
- `LoggingMiddleware` no longer fails with "Interface Monolog\Processor\ProcessorInterface not found" when the optional `monolog/monolog` package is not installed. `RequestIdProcessor` no longer implements Monolog's `ProcessorInterface`; Monolog still accepts it as a callable processor.

## [1.2.0] - 2026-10-22

### Changed
- PHP requirement raised to `~8.4.27 || ~8.5.12` (releases patched for php2shell: CVE-2026-109618, CVE-2026-109619). PHP 8.2 and 8.3 are no longer supported.
- Updated development dependencies: phpunit/phpunit ^13.4, phpstan/phpstan ^2.3, slevomat/coding-standard ^8.31, squizlabs/php_codesniffer ^4.0.1, monolog/monolog ^3.12.

## [1.1.0] - 2025-12-25

### Fixed
- `ServiceNotFoundException` in setups without a configured `LoggerInterface`: the `ConfigProvider` registers `NullLogger` as the default, and `LoggingMiddlewareFactory` checks for a missing logger. Loggers configured by the application still take precedence.

## [1.0.0] - 2025-11-27

### Added
- Initial release of HTTP Request Logger middleware
- PSR-3 HTTP request logging middleware
- Request ID generation and tracking
- Performance monitoring (response time)
- Automatic request/response logging
- PSR-15 middleware implementation
- Customizable log levels
- Request ID injection into responses
- Structured logging support
- Framework-agnostic implementation
- Zero-configuration default setup
- Comprehensive test suite
- Complete documentation with examples

[Unreleased]: https://github.com/methorz/http-request-logger/compare/v1.4.1...HEAD
[1.4.1]: https://github.com/methorz/http-request-logger/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/methorz/http-request-logger/releases/tag/v1.4.0
[1.3.0]: https://github.com/methorz/http-request-logger/releases/tag/v1.3.0
[1.2.1]: https://github.com/methorz/http-request-logger/releases/tag/v1.2.1
[1.2.0]: https://github.com/methorz/http-request-logger/releases/tag/v1.2.0
[1.1.0]: https://github.com/methorz/http-request-logger/releases/tag/v1.1.0
[1.0.0]: https://github.com/methorz/http-request-logger/releases/tag/v1.0.0
