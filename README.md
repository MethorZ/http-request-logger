# MethorZ Structured Logging

**PSR-3 structured logging with request tracking and performance monitoring for PSR-15 applications**

[![CI](https://github.com/MethorZ/http-request-logger/actions/workflows/ci.yml/badge.svg)](https://github.com/MethorZ/http-request-logger/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/MethorZ/http-request-logger/graph/badge.svg)](https://codecov.io/gh/MethorZ/http-request-logger)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg)](https://phpstan.org/)
[![PHP Version](https://img.shields.io/badge/php-~8.4.28%20%7C%7C%20~8.5.13%20%7C%7C%20~8.6.0-blue)](https://php.net)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

Automatically add request IDs and performance metrics to all logs in PSR-15 middleware applications. Zero configuration, framework-agnostic, production-ready.

---

## ✨ Features

- 🔖 **Request ID Tracking** - Unique ID for every request, added to all logs automatically
- ⏱️ **Performance Monitoring** - Track execution time and memory usage for requests and operations
- 🎯 **PSR-15 Middleware** - Drop-in middleware for automatic logging
- 📊 **Structured Logs** - JSON-compatible context for easy parsing and analysis
- 🔧 **PSR-3 Compatible** - Works with any PSR-3 logger (Monolog, etc.)
- 🌐 **Response Headers** - Optionally adds `X-Request-ID` header to responses
- 🚀 **Zero Configuration** - Works out-of-the-box with sensible defaults
- 🎨 **Customizable** - Full control over processors and logging behavior

---

## 📦 Installation

```bash
composer require methorz/http-request-logger
```

---

## 🚀 Quick Start

### **1. Add Middleware to Your Application**

```php
use MethorZ\RequestLogger\Middleware\LoggingMiddleware;

// Mezzio / Laminas
$app->pipe(new LoggingMiddleware($logger));

// Any PSR-15 application
$dispatcher->pipe(new LoggingMiddleware($logger));
```

That's it! Every request will now have:
- Unique request ID in all logs
- Request start/end logging
- Automatic performance metrics
- Exception logging with context

---

## 📖 Detailed Usage

### **Request ID Processor**

Adds a unique request ID to all log records:

```php
use MethorZ\RequestLogger\Processor\RequestIdProcessor;
use Monolog\Logger;

$logger = new Logger('app');
$logger->pushProcessor(new RequestIdProcessor());

$logger->info('User logged in', ['user_id' => 123]);
// Log output includes: {"message": "User logged in", "extra": {"request_id": "req_..."}"}
```

IDs are `req_` followed by 32 random hex characters (128 bits from `random_bytes()`).

**Custom Request ID**:
```php
$processor = new RequestIdProcessor('custom-request-id');
```

**Retrieve Request ID**:
```php
$requestId = $processor->getRequestId();
```

**New request**: a processor instance keeps its ID until you change it. Call `reset()` once per
request (it returns the new ID, or uses the one you pass) and `clear()` when the request ends. In
a long-running worker (Swoole, RoadRunner, ReactPHP) a shared instance would otherwise stamp every
request with the same ID. `LoggingMiddleware` does both for you.

> Register the processor **either** on the logger yourself (`pushProcessor()`) **or** pass it to
> `LoggingMiddleware`, which pushes it for the duration of each request and pops it afterwards.
> Doing both registers it twice.

### **Performance Logger**

Track performance metrics for operations:

```php
use MethorZ\RequestLogger\Logger\PerformanceLogger;

$perfLogger = new PerformanceLogger($logger);

// Method 1: Measure callable (preferred, logs even if the callable throws)
$result = $perfLogger->measure('api-call', function () use ($apiClient) {
    return $apiClient->fetchData();
}, ['endpoint' => '/api/users']);

// Method 2: Manual timing
$startTime = microtime(true);
$users = $repository->findAll();
$perfLogger->logOperation('database-query', $startTime, ['query' => 'SELECT * FROM users']);

// Method 3: Log request performance
$startTime = microtime(true);
// ... handle request ...
$perfLogger->logRequest($startTime, [
    'method' => 'POST',
    'uri' => '/api/users',
    'status' => 201,
]);
```

**Logged Performance Metrics**:
```json
{
    "message": "Performance: database-query",
    "context": {
        "operation": "database-query",
        "duration_ms": 45.23,
        "memory_peak_mb": 12.5,
        "query": "SELECT * FROM users"
    }
}
```

### **Logging Middleware**

PSR-15 middleware for automatic request logging:

```php
use MethorZ\RequestLogger\Middleware\LoggingMiddleware;
use MethorZ\RequestLogger\Processor\RequestIdProcessor;

// Basic usage
$middleware = new LoggingMiddleware($logger);

// Shared request ID processor (e.g. from your container): the middleware calls reset()
// at the start of every request, so each request gets a fresh ID, and clear() at the end.
// An ID passed to the constructor is therefore replaced; do not also push this processor
// onto the logger yourself, the middleware does that per request.
$processor = new RequestIdProcessor();
$middleware = new LoggingMiddleware($logger, $processor);

// Disable X-Request-ID header
$middleware = new LoggingMiddleware($logger, null, false);

// Opt in to logging exception messages (may contain personal data)
$middleware = new LoggingMiddleware($logger, logExceptionMessage: true);

// Opt in to path redaction: every match of these PCRE patterns is logged as REDACTED
$middleware = new LoggingMiddleware($logger, redactPathPatterns: [
    '#(?<=/reset/)[^/]+#',   // /password/reset/abc123 -> /password/reset/REDACTED
    '#(?<=/invite/)[^/]+#',
]);
```

An invalid pattern throws `InvalidArgumentException` when the middleware is created.

**Privacy defaults**:

- The logged `uri` never contains userinfo (`user:password@`) or the fragment.
- Every query parameter value is replaced with `REDACTED`; parameter names are kept.
  Entries without a value (`?TOKEN`) or with only `=` padding (`?dG9rZW4==`) are
  replaced with `REDACTED` as a whole, because they may be bare secrets.
  `https://user:pw@example.com/reset?token=abc&page=2` is logged as
  `https://example.com/reset?token=REDACTED&page=REDACTED`.
- Path parameter values are replaced with `REDACTED` (`/app;jsessionid=abc` is logged as `/app;jsessionid=REDACTED`); names are kept.
- Other values in the URI path are logged as they are, unless you configure path redaction
  (see below).
- Exception messages are not logged unless `logExceptionMessage` is `true`,
  because messages such as database duplicate-key errors can contain emails.

**What It Logs**:

Request start:
```json
{
    "message": "Request started",
    "context": {
        "method": "POST",
        "uri": "https://example.com/api/users",
        "request_id": "req_5f0c1b7e9a3d4c28b61e0f7a92d4c3e8"
    }
}
```

Request completion:
```json
{
    "message": "Request completed",
    "context": {
        "method": "POST",
        "uri": "https://example.com/api/users",
        "status": 201,
        "duration_ms": 127.45,
        "memory_peak_mb": 15.2,
        "request_id": "req_5f0c1b7e9a3d4c28b61e0f7a92d4c3e8"
    }
}
```

Exception (an `"exception"` field with the message is added only when `logExceptionMessage` is enabled):
```json
{
    "message": "Request failed with exception",
    "context": {
        "method": "POST",
        "uri": "https://example.com/api/users",
        "exception_class": "App\\Exception\\NotFoundException",
        "request_id": "req_5f0c1b7e9a3d4c28b61e0f7a92d4c3e8"
    }
}
```

---

## 🎯 Use Cases

### **Distributed Tracing**

Correlate logs across services using request IDs:

```php
// Service A
$requestId = $processor->getRequestId();
$client->request('POST', '/api/service-b', [
    'headers' => ['X-Request-ID' => $requestId],
]);

// Service B receives request with same ID
// All logs from both services share the request ID
```

### **Performance Bottleneck Detection**

Track slow operations:

```php
$result = $perfLogger->measure(
    'slow-operation',
    fn () => $this->processData($largeDataset),
    ['records_processed' => count($largeDataset)],
    LogLevel::WARNING, // Use WARNING level if it's slow
);
```

### **Production Debugging**

Find all logs for a specific request:

```bash
# Filter logs by request ID
cat app.log | jq 'select(.extra.request_id == "req_5f0c1b7e9a3d4c28b61e0f7a92d4c3e8")'
```

---

## 🔧 Configuration

### **Mezzio Configuration**

```php
// config/autoload/logging.global.php
use MethorZ\RequestLogger\Middleware\LoggingMiddleware;
use MethorZ\RequestLogger\Processor\RequestIdProcessor;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

return [
    'dependencies' => [
        'factories' => [
            LoggerInterface::class => function (ContainerInterface $container): Logger {
                $logger = new Logger('app');
                $logger->pushHandler(new StreamHandler('php://stdout', Logger::INFO));
                return $logger;
            },
            // Shared instance: LoggingMiddleware resets it for every request and pushes it
            // onto the logger itself, so do not call $logger->pushProcessor() for it as well
            RequestIdProcessor::class => fn() => new RequestIdProcessor(),
            LoggingMiddleware::class => function (ContainerInterface $container): LoggingMiddleware {
                return new LoggingMiddleware(
                    $container->get(LoggerInterface::class),
                    $container->get(RequestIdProcessor::class),
                );
            },
        ],
    ],
];

// config/pipeline.php
$app->pipe(LoggingMiddleware::class);
```

When you use `MethorZ\RequestLogger\Integration\Mezzio\ConfigProvider`, the bundled
`LoggingMiddlewareFactory` uses your `LoggerInterface` service, or a `NullLogger` when none
is registered. The package does not register a `LoggerInterface` service itself. Options:

```php
// config/autoload/request-logging.global.php
return [
    'request_logging' => [
        'add_request_id_header' => true,
        'log_exception_message' => false, // opt-in: messages may contain personal data
        'redact_path_patterns' => ['#(?<=/reset/)[^/]+#'], // opt-in: matches in the path are logged as REDACTED
    ],
];
```

The factory checks option types strictly: the two flags must be booleans (a string such as `"false"`
is rejected instead of being treated as true) and `redact_path_patterns` must be a list of strings.
Otherwise it throws `InvalidArgumentException`.

**X-Request-ID and exceptions**: the header is added to responses the handler returns. When the
handler throws, there is no response to add it to (the exception propagates, as PSR-15 requires),
so the ID appears only in the "Request failed with exception" log record. Put an error handler
inside this middleware if error responses must carry the header.

---

## 📊 Log Structure

All logs follow a consistent structure for easy parsing:

```json
{
    "message": "User action",
    "context": {
        "user_id": 123,
        "action": "login"
    },
    "level": 200,
    "level_name": "INFO",
    "channel": "app",
    "datetime": "2024-11-26T10:30:45.123456+00:00",
    "extra": {
        "request_id": "req_5f0c1b7e9a3d4c28b61e0f7a92d4c3e8"
    }
}
```

---

## 🔍 Monolog Integration

Works seamlessly with Monolog:

```php
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Formatter\JsonFormatter;
use MethorZ\RequestLogger\Processor\RequestIdProcessor;

$logger = new Logger('app');

// JSON formatter for structured logs
$handler = new StreamHandler('php://stdout', Logger::INFO);
$handler->setFormatter(new JsonFormatter());
$logger->pushHandler($handler);

// Add request ID processor
$logger->pushProcessor(new RequestIdProcessor());
```

Without `LoggingMiddleware`, call `reset()` on that processor at the start of each request. With the
middleware, hand the processor to the middleware instead of pushing it yourself.

---

## 🧪 Testing

```bash
# Run tests
composer test

# Static analysis
composer analyze

# Code style
composer cs-check
composer cs-fix
```

---

## 🔗 Related Packages

This package is part of the MethorZ HTTP middleware ecosystem:

| Package | Description |
|---------|-------------|
| **[methorz/http-dto](https://github.com/methorz/http-dto)** | Automatic HTTP ↔ DTO conversion with validation |
| **[methorz/http-problem-details](https://github.com/methorz/http-problem-details)** | RFC 7807 error handling middleware |
| **[methorz/http-cache-middleware](https://github.com/methorz/http-cache-middleware)** | HTTP caching with ETag support |
| **[methorz/http-request-logger](https://github.com/methorz/http-request-logger)** | Structured logging (this package) |
| **[methorz/openapi-generator](https://github.com/methorz/openapi-generator)** | Automatic OpenAPI spec generation |

These packages work together seamlessly in PSR-15 applications.

---

## 📄 License

MIT License. See [LICENSE](LICENSE) for details.

---

## 🤝 Contributing

Contributions welcome! See [CONTRIBUTING.md](CONTRIBUTING.md) for guidelines.

---

## 🔗 Links

- [Changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md)
- [Security](SECURITY.md)
- [Issues](https://github.com/MethorZ/http-request-logger/issues)

