# Changelog

All notable changes to A2A Forge are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `a2a-forge/core` — framework-independent A2A protocol core: nine-state task
  lifecycle (`A2aTaskState`), protocol types (`A2aMessage`, `AgentCardData`,
  `ExecutionRequest`, `ExecutionResult`, `ExecutionEvent`, `TaskRecord`,
  `A2aError`), `TaskExecutionService` lifecycle owner, `TaskStoreInterface`
  persistence port with `InMemoryTaskStore` reference implementation,
  `TaskWorker` claim/lease loop, agent card contracts, client capability
  interfaces (`A2aClientInterface`, `StreamingA2aClientInterface`,
  `TaskListClientInterface`, `ExtendedCardClientInterface`).
- `a2a-forge/storage-sqlite` — PDO-SQLite implementation of `TaskStoreInterface`
  with atomic claiming, leases, append-only history, idempotent submission,
  lightweight cursor reads (`snapshotWithCursor()`/`eventsAfter()` via
  `TaskEventCursorReaderInterface`, no full-history hydration on polls).
- `a2a-forge/client-http` — bounded HTTP transport: `BoundedHttpClientInterface`,
  `GuzzleBoundedHttpClient` with per-request timeouts, response-size limits,
  redirect policy enforcement, and `GuzzleStreamingHttpTransport` for SSE
  streaming.
- `a2a-forge/client` — native JSON-RPC protocol client (`JsonRpcA2aClient`)
  implementing `A2aClientInterface`, `ClientConfig`, Agent Card discovery,
  F-A9 lossless remote-state mapping, transport error categorization
  (`timeout`/`connection`/`response_too_large`/`invalid_response`/`http_error`).
- `a2a-forge/mezzio` — Mezzio/PSR-15 integration: JSON-RPC and HTTP+JSON
  protocol handlers, Agent Card discovery handler, route registration,
  typed `ServerConfig`, `AgentServer` composition root, PSR-11 factories.
- Streaming support (P1/P1.8): lazy SSE stream, cursor-tail event factory,
  REST (`message:stream`) and JSON-RPC (`SendStreamingMessage`) streaming
  handlers, stream frame decoder, SSE parser, streaming configuration
  (poll/page/max-lifetime), capability default `false` (explicit host opt-in).
- Streaming hardening (P1.11): `TRANSPORT_SINK_FAILURE` category for sink
  exceptions (bounded 256-byte diagnostics, remote state preserved, transport
  body closed), `overallTimeoutSeconds` configuration with validation (null
  or positive values accepted; zero/negative/non-finite rejected),
  `StreamTransportException` categories (`overall_deadline`/`idle_read`/
  `connection`) mapping to `timeout`/`connection` classifications,
  server-side stream config validation (`streamPollIntervalMs`/`streamPageSize`
  rejected at construction time).
- `integration/two-agent/` — live two-agent interoperability harness over
  loopback HTTP: 15 test scenarios covering discovery, blocking/async
  execution, persistence, cancellation, idempotency, budget, unknown-state,
  oversize responses, and transport failures.

### Changed

- `packages/client/src/ClientConfig.php` — added `overallTimeoutSeconds`
  parameter (default `null` = no overall deadline) to `fromArray()` parsing.
- `packages/client/src/AbstractStreamingA2aClient.php` — streaming send now
  passes `overallTimeoutSeconds` to the transport instead of hardcoded `null`;
  sink exceptions caught and converted to `stillRunningResult` with
  `TRANSPORT_SINK_FAILURE` metadata; `classifyTransportError()` maps
  `StreamTransportException` categories to `timeout`/`connection`.
- `packages/client-http/src/StreamedHttpResponse.php` — overall deadline
  expiry throws `StreamTransportException` with `CATEGORY_OVERALL_DEADLINE`;
  read failures throw with `CATEGORY_IDLE_READ`.
- `packages/client-http/src/StreamTransportException.php` — added
  `CATEGORY_OVERALL_DEADLINE`, `CATEGORY_IDLE_READ`, `CATEGORY_CONNECTION`
  constants and `public readonly string $category` property.
- `packages/mezzio/src/Handler/RestHandler.php` / `JsonRpcHandler.php` —
  constructor rejects zero/negative `streamPollIntervalMs` and
  `streamPageSize` at construction time.

### Known limitations

- Streaming capability defaults to `false` and must be explicitly enabled
  by the host (`AgentCardData.capabilities.streaming`).
- Agent text is delivered as `artifactUpdate` frames, not conversational
  `message` frames; strict conversational receivers should treat this as a
  documented limitation, not a bug.
- Swoole disconnect detection: no reliable client-connected signal reaches
  the PSR-7 stream; departed subscribers may poll until terminal state or
  max lifetime.
- Continued-task streaming requires `StreamingTaskDriverInterface`; without
  it, continued-task sends return `unsupportedOperation`.
- Authorization is the host's responsibility via Mezzio middleware placed
  before the protocol handlers; Forge performs no authorization.

### Removed

None.

### Deprecated

None.

### Fixed

None in this release cycle — all P1/P1.11 changes are additive hardening.

## [1.0.0] — unreleased

This changelog documents pre-release development history. No version tag
has been created yet. The first public release will be tagged `1.0.0`
across all five packages (`a2a-forge/core`, `a2a-forge/client`,
`a2a-forge/client-http`, `a2a-forge/mezzio`, `a2a-forge/storage-sqlite`).
