# Contributing to A2A Forge

Thank you for considering a contribution to A2A Forge.

A2A Forge is a modular, framework-independent PHP SDK for building
interoperable AI agents using the [Agent2Agent (A2A)](https://a2a-protocol.org)
protocol. The project consists of five packages developed together in one
monorepo:

| Package | Responsibility |
|---|---|
| `a2a-forge/core` | Protocol types, task lifecycle, execution contracts (repo root) |
| `a2a-forge/client` | Native JSON-RPC protocol client, `ClientConfig`, Agent Card discovery |
| `a2a-forge/client-http` | Bounded HTTP transport (`GuzzleBoundedHttpClient`, SSE streaming) |
| `a2a-forge/mezzio` | Mezzio/PSR-15 server integration (handlers, routing, composition) |
| `a2a-forge/storage-sqlite` | PDO-SQLite `TaskStoreInterface` implementation |

The packages live under `packages/` during development and are subtree-split
into independent repositories at release time. See
[`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) for the package boundary model.

## Architectural principles

Please respect these boundaries when contributing:

- **CORE remains framework-independent.** `a2a-forge/core` must never acquire
  HTTP, database, LLM, framework, or PSR dependencies. Transport concerns live
  in `client-http`; persistence concerns live in `storage-sqlite`; framework
  integration lives in `mezzio`.
- **Optional integrations stay isolated.** No package should acquire an
  unnecessary dependency on a sibling package.
- **Avoid unnecessary abstractions and package proliferation.** Do not add a
  new package unless a genuine architectural boundary requires it.
- **No production reflection without explicit justification and documentation.**
- **No deprecated APIs.** Prefer additive, backward-compatible changes.
- **No host-specific dependencies in public Forge packages.** Contributions
  must be usable by any A2A host, not just the originating application.

## Development environment

### Requirements

- PHP ≥ 8.3
- Composer 2
- For SQLite storage tests: `ext-pdo` and `ext-pdo_sqlite`
- For Mezzio integration tests: no hard ext-swoole requirement (Swoole is
  feature-detected, not required)

No other runtime dependencies are required for `a2a-forge/core`.

### Composer setup

Each package has its own `composer.json` and can be developed independently:

```bash
# From the monorepo root (development only)
composer install

# From an individual package directory (e.g. packages/client-http/)
composer install
```

During monorepo development, subpackages use Composer `path` repositories
that reference sibling packages in-tree. These path repositories are
development scaffolding and are removed before publication. Do not rely on
them when installing published packages.

## Running tests

### Individual packages

Each package has its own `phpunit.xml.dist` and test suite:

```bash
# From the package directory (e.g. packages/storage-sqlite/)
php vendor/bin/phpunit --no-coverage
```

Expected results (all suites pass):

| Suite | Tests | Assertions |
|---|---|---|
| `a2a-forge/core` (repo root) | 207 | 16,781 |
| `packages/client` | 115 | 393 |
| `packages/client-http` | 73 | 208 |
| `packages/mezzio` | 189 | 757 |
| `packages/storage-sqlite` | 85 | 220 |
| `integration/two-agent` | 15 | 43 |

### Two-agent integration tests

The two-agent harness (`integration/two-agent/`) runs two independent PHP
A2A agents over loopback HTTP. From its directory:

```bash
composer install
php vendor/bin/phpunit --no-coverage
```

This spawns and tears down real server/worker processes; logs and databases
are written to a per-run directory under the system temp dir.

## Coding standards

The repository includes `phpcs.xml.dist` (PSR-12 based, with documented
deviations: 140-character line limit, test double file-sharing permitted).
The tool `squizlabs/php_codesniffer` is declared as a root development
dependency in `composer.json`. Run it from the repository root:

```bash
composer cs
```

Static analysis is provided by Psalm, installed as a root development
dependency (`vimeo/psalm: ^6`). Its configuration is in `psalm.xml`
(analysis level 2, scanning `packages/core/src/`). Run it from the repository root:

```bash
vendor/bin/psalm
```

Psalm reports some public SDK surface (interface methods, properties,
classes) as unused because they are consumed externally rather than within
Forge itself. These findings are intentional and should not be suppressed
or baselined without deliberate review. PHPStan is not installed or
configured.

## Tests accompanying changes

Every user-facing change should include or update tests:

- **Bug fixes:** add a regression test that fails before the fix and passes
  after.
- **New functionality:** add unit tests covering the new behavior, including
  edge cases and invalid inputs.
- **Architecture boundary changes:** update the relevant `PackageBoundaryTest`
  (each package has one) if forbidden-import rules change.
- **Streaming changes:** the two-agent integration harness should exercise
  the new behavior end-to-end over real sockets.

Tests use PHPUnit 13. Follow the existing naming and assertion style in each
package's `tests/` directory.

## API and backward compatibility

- No breaking changes to public APIs in a `1.x` minor release.
- Additive changes (new methods, new constants, new optional parameters) are
  preferred over modifying existing signatures.
- The `client → client-http` runtime dependency is intentional and documented;
  do not remove it without updating the architecture documentation.
- `a2a-forge/core` has zero Composer runtime dependencies — do not add any.

## Documentation expectations

- Public-facing changes should be reflected in `README.md` and the relevant
  package `README.md` under `packages/*/`.
- Streaming behavior is documented in
  `docs/architecture/A2A-FORGE-STREAMING-CONTRACT.md`; streaming changes
  should update that document.
- Architectural boundary changes belong in `docs/ARCHITECTURE.md`.
- Do not copy implementation reports into user-facing documentation; keep
  documentation concise and focused on what consumers need to know.

## Pull request expectations

1. **Fork or branch from `main`.** Work on a descriptive branch name.
2. **Run the full test suite** for the affected package before opening the PR.
   If your change touches multiple packages, run each affected package's suite.
3. **Verify PHP syntax** on all changed files (`php -l`).
4. **Include tests** for new or changed behavior (see "Tests accompanying
   changes" above).
5. **Keep PRs focused.** One logical change per PR; avoid bundling unrelated
   cleanups.
6. **Describe the "why," not just the "what."** Reference architectural
   principles or design decisions where relevant.
7. **Do not modify Composer manifests** (add/remove dependencies, change
   version constraints, add path repositories) without explicit maintainer
   approval — these affect all consumers.

## Questions

Open an issue for design questions, architectural discussions, or bugs. Pull
requests are welcome for bug fixes, tests, documentation, and additive features
that respect the package boundaries above.
