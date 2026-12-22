# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.1.2] - 2026-12-22

### Fixed
- **Multiple clients**: a client with `retry_attempts: 0` or `enable_circuit_breaker: false` was given the retry handler and circuit breaker of the client configured before it.
- **Multiple clients**: with no client named `default`, autowiring `N8nClientInterface` failed on the missing `n8n.client` service. It is now the client named `default`, or the first configured client when none has that name. A configuration without clients no longer breaks the container.
- **Callbacks were lost when the response handler threw.** The endpoint answered `200` and marked the request as handled, so a retry by n8n got `409`. It now answers `500` and the request stays pending until a callback is handled or the request expires. `N8nResponseReceivedEvent` with the error is still dispatched. If your handler can fail halfway, make it safe to run twice.
- **Response mapping**: a constructor parameter with a default value that is missing from the response (or `null` where the parameter does not accept it) gets its default instead of failing with a `TypeError`.
- **Response mapping**: a response that does not fit the response class no longer throws a `TypeError` out of `send()` after n8n already ran the workflow. The mapped response is `null` and a warning is logged (the failure used to be dropped silently for other errors).
- `sendSync()` maps the response to `getN8nResponseClass()` like `send()` does; before, `getMappedResponse()` was always `null` there, while `MockN8nClient` mapped it. `MockN8nClient` now uses the same mapper as the real client (classes without a constructor are mapped through their properties; a response that does not fit leaves the mapped response `null` instead of throwing).
- **Circuit breaker**: HTTP 4xx responses of one workflow (unknown workflow, rejected payload) no longer open the breaker for every workflow of the client. Transport errors, timeouts, 5xx, 408 and 429 still count.
- **Circuit breaker**: requests refused by an open breaker stayed in the request tracker's memory, which grew in long-running workers.
- `isHealthy()` called `/health`; n8n serves its health check on `/healthz`.
- **Documentation**: the README called three `N8nPayloadInterface` methods optional; the interface requires them.

### Added
- Clients can be autowired by argument name: `N8nClientInterface $billingClient` is the client configured as `billing`.

### Changed
- `N8nClient` takes an optional logger as its last constructor argument.

## [2.1.1] - 2026-11-06

### Fixed
- A signed callback whose `_n8n_bundle.handler_id` or `client_id` is not a string no longer fails with HTTP 500; the value is ignored.

### Changed
- **Development**: PHPStan 2 at level `max`, PHPUnit 11.5 with test metadata as attributes, and the test suite fails on deprecations triggered by the bundle's own code. `symfony/phpunit-bridge` was unused and is no longer a dev dependency. The Taskfile Symfony matrix (`test:sf64`, `test:sf74`, `test:sf8`) now really pins the Symfony version, the same way CI does.

## [2.1.0] - 2026-10-01

### Security
- **Callbacks must be signed.** The callback endpoint accepted any POST that carried a `_n8n_bundle.uuid`, so anyone who could reach it could forge an n8n response: dispatch `N8nResponseReceivedEvent` with arbitrary data and, for a pending request, run its response handler. `sendWithCallback()` now hands n8n a callback URL with an expiry and an HMAC-SHA256 of the request UUID (also echoed in the `_n8n_bundle` block); the endpoint answers `401` without a valid signature and `409` to a callback that was already handled.
- The callback controller no longer writes the raw request body of an invalid callback to the log.

### Fixed
- **Callback handlers never ran under PHP-FPM.** Pending requests lived in the memory of the process that sent them, so a callback (handled by another worker) never found its handler. They are now kept in a cache pool (`tracking.cache_pool`, default `cache.app`) and the handler is found again by `getHandlerId()` among services implementing `N8nResponseHandlerInterface` (autoconfigured with the `n8n.response_handler` tag).

### Added
- `callback.secret` (default: `kernel.secret`), `callback.require_signature` (default `true`) and `tracking.cache_pool` (default `cache.app`).

### Deprecated
- `callback.route_path` was never used. Define the callback route in your routing configuration (see the README).

## [2.0.1] - 2026-06-26

### Added
- **Documentation**: new "Error Handling" section covering the exception hierarchy, retry behavior, circuit breaker and test webhooks; documented the `N8nResponse` object accessors.

### Fixed
- **Documentation**: corrected the `send()` / `sendSync()` return type in the README — they return an `N8nResponse` object, not an array.

### Changed
- **Package metadata**: fixed `homepage` to the current repository URL, added a `support` section, and corrected the author name in `composer.json`.

## [2.0.0] - 2026-06-26

### Added
- **Symfony 8.0 Support**: Full compatibility with Symfony 8.0
- **PHP 8.4 Support**: Tested and verified with PHP 8.4
- **Enhanced CI/CD Pipeline**: Matrix testing across all supported PHP and Symfony versions
- **Full RequestMethod Support**: HTTP client now respects `getN8nRequestMethod()` from payload (GET, POST_JSON, POST_FORM, PUT, PATCH)
- **Test Webhook Support**: New `use_test_webhook` option targets n8n test webhooks (`/webhook-test/`), allowing use of unpublished workflows during development

### Changed
- **Minimum PHP Version**: Now requires PHP 8.2+ (previously 8.1)
- **Route Attribute Namespace**: Updated from deprecated `Annotation\Route` to `Attribute\Route`
- **PHPUnit Configuration**: Updated for PHPUnit 10/11 compatibility
- **Stricter Deprecation Testing**: Enhanced deprecation detection in tests
- **N8nRequest**: Added `requestMethod` property for proper HTTP method handling

### Fixed
- **Memory Leak in RequestTracker**: Fixed missing `completeRequest()` call on successful `send()` - requests were never removed from tracker causing memory growth
- **RequestMethod Ignored**: `N8nPayloadInterface::getN8nRequestMethod()` is now properly used by `N8nHttpClient` to set HTTP method and Content-Type
- **Circuit Breaker Missed Transport Failures**: `N8nClient::send()` now records a failure for transport-level errors (timeouts, connection failures), not only HTTP error statuses, so the breaker can actually open on outages
- **Hardcoded Callback Route**: `sendWithCallback()` now uses the configured `callback.route_name` instead of a hardcoded `n8n_callback`
- **Double Slash in URLs**: `getWebhookUrl()` and `healthCheck()` now trim trailing slashes from `base_url`
- **Retries Never Triggered on Network Failures**: the HTTP response is now materialized inside `N8nHttpClient`, so the retry handler actually re-attempts transport errors, timeouts and HTTP 5xx (previously the lazy response made the retry loop succeed on the first attempt)
- **Untyped Transport Errors**: transport/timeout failures are now wrapped in `N8nCommunicationException` / `N8nTimeoutException` (typed via Symfony's `TransportExceptionInterface` / `TimeoutExceptionInterface`) instead of leaking raw Symfony exceptions; timeout detection no longer relies on string matching

### Breaking Changes
- PHP 8.1 is no longer supported
- Symfony 8.0 requires PHP 8.4+ (Symfony framework requirement)
- `N8nHttpClient::sendWebhook()` now returns a materialized `Freema\N8nBundle\Dto\N8nHttpResult` instead of a lazy `Symfony\...\ResponseInterface` (internal collaborator; affects code that called `N8nHttpClient` directly)

## [1.1.0] - 2025-07-14

### Added
- **N8nResponse DTO**: New response object for type-safe response handling
- **HTTP Proxy Support**: Enterprise-ready proxy configuration with environment variable support
- **Enhanced Service Configuration**: Improved DI container integration with proper interface aliases
- **Type-Safe Response Handling**: Replaced array returns with proper N8nResponse objects

### Changed
- **N8nClient Interface**: Updated to return N8nResponse objects instead of arrays
- **Response Processing**: Enhanced response handling with `isSuccess()`, `getUuid()`, `getResponse()` methods
- **Configuration Structure**: Added proxy configuration options to bundle configuration
- **Health Check**: Enhanced with proxy support for enterprise environments

### Fixed
- **DemoController**: Fixed array access error when using N8nResponse objects
- **Type Safety**: Improved type declarations throughout the codebase
- **Error Handling**: Enhanced exception management and error reporting

### Technical Improvements
- Better encapsulation with proper response object methods
- Consistent code formatting across the entire codebase
- Enhanced type declarations (`array|object|null` for mapped responses)
- Improved service definitions and DI integration

## [1.0.0] - 2025-07-13

### Added
- Core N8n Bundle implementation for Symfony
- Type-safe communication using PHP interfaces (`N8nPayloadInterface`, `N8nResponseHandlerInterface`)
- Three communication modes: Fire & Forget, Async with callback, Sync
- UUID tracking system for request/response pairing
- Robust error handling with retry mechanism and circuit breaker
- Event-driven architecture for monitoring and logging
- Multi-instance support for different environments (dev/staging/prod)
- Dry run mode for testing without actual sending
- Symfony Web Profiler integration with debug panel
- Docker development environment with Taskfile.yml
- Complete test application with demo endpoints
- Automatic logging of all N8n operations
- Callback controller for receiving responses from N8n
- Cleanup command for removing old requests
- Configuration through Symfony config with validation
- Optional response entity mapping for type-safe handling
- Environment variable support for sensitive data

### Technical Details
- PHP 8.2+ support
- Symfony 6.4+ and 7.0+ compatibility
- PSR-4 autoloading
- Complete DI container integration
- Event subscriber for automatic logging
- HTTP client with configurable timeout and retry
- Circuit breaker pattern for protection against overload
- PHPStan static analysis integration
- PHP CS Fixer code style enforcement
- PHPUnit testing framework with coverage reports
- GitHub Actions CI/CD pipeline

---

## Change Format

- **Added** - new features
- **Changed** - changes in existing functionality
- **Deprecated** - features that will be removed
- **Removed** - removed features
- **Fixed** - bug fixes
- **Security** - security fixes

## Compatibility

### Symfony versions
- ✅ Symfony 6.4.x (LTS) - PHP 8.2+
- ✅ Symfony 7.0.x - PHP 8.2+
- ✅ Symfony 7.1.x - PHP 8.2+
- ✅ Symfony 8.0.x - PHP 8.4+ (Symfony requirement)

### PHP versions
- ✅ PHP 8.2 (Symfony 6.4, 7.x)
- ✅ PHP 8.3 (Symfony 6.4, 7.x)
- ✅ PHP 8.4 (all Symfony versions including 8.0)

### N8n versions
- ✅ N8n 1.0+
- ✅ N8n Cloud
- ✅ Self-hosted N8n

## Migration

### From 2.0 to 2.1
- **n8n workflows** must post the callback to the `callback_url` they receive in `_n8n_bundle` (it now carries `expires` and `signature`), or echo the whole `_n8n_bundle` block in the callback body. A workflow that posts only the UUID to a fixed URL gets `401`; set `callback.require_signature: false` only for as long as it takes to update such workflows.
- **Response handlers** used with `sendWithCallback()` should be services, so a callback handled by another PHP process can find them. Autoconfigured services need no change.
- **Several servers** receiving callbacks need a shared `tracking.cache_pool` (e.g. a Redis pool); the default `cache.app` is per server.
- **`framework.secret` must be set** (or `callback.secret`); `sendWithCallback()` refuses to sign with an empty secret.
- `n8n:cleanup` only clears requests tracked in the current process; pooled requests expire after `tracking.max_request_age_seconds`.

### From version 0.x to 1.x
This is the first stable release - no migration needed.

## Planned Features

### v1.2.0
- [ ] Batch operations for bulk sending
- [ ] Metrics and monitoring integration (Prometheus)
- [x] Webhook signature verification (callbacks, 2.1)
- [ ] Enhanced retry strategies (exponential backoff)

### v1.3.0
- [ ] N8n REST API integration (beyond webhooks)
- [ ] Workflow management features
- [ ] Caching layer for frequently used requests
- [ ] Rate limiting support
