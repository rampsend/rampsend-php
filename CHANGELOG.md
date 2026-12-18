# Changelog

All notable changes to this library are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and versions follow
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-18

### Added

- Every operation of API version 2026-12-07 as `$client->resource->method()`, generated from the shared manifest.
- Retries limited to short-term conditions, automatic idempotency keys, `…All()` auto-pagination.
- `$client->webhooks->verify()` / `Rampsend\Webhook::verify()` for Standard Webhooks signatures.
- Typed exceptions with stable error codes, request ids and field pointers.
- Requires PHP 8.2 or newer, so `#[\SensitiveParameter]` keeps the API key and webhook secrets out of stack traces.
- Full API coverage (308 operations), CSV downloads returned as strings, long-poll timeouts, and `Rampsend\Confirmation` for two-step answers.
