# Security Policy

## Supported versions

A2A Forge has not yet published a stable release. The first release will be
tagged `1.0.0` across all five packages (`a2a-forge/core`,
`a2a-forge/client`, `a2a-forge/client-http`, `a2a-forge/mezzio`,
`a2a-forge/storage-sqlite`). No prior release versions are supported.

## Scope

Security issues in scope include:

- Vulnerabilities in protocol handling that could allow remote code
  execution, information disclosure, or denial of service through crafted
  A2A messages or SSE streams.
- Bypasses of transport bounds (per-request timeouts, response-size limits,
  redirect policies) in `a2a-forge/client-http`.
- Authentication or authorization bypasses in Mezzio protocol handlers
  (`a2a-forge/mezzio`).
- Task store isolation issues in `a2a-forge/storage-sqlite` that could
  allow cross-task data access.

Authorization is the host's responsibility, enforced by Mezzio middleware
placed before the protocol handlers (see
`docs/architecture/A2A-FORGE-STREAMING-CONTRACT.md`, "Security and
authorization"). Forge performs no authorization itself.

## Reporting vulnerabilities

**Do not disclose exploitable vulnerabilities publicly** (including in
GitHub issues, pull requests, or public forums) before coordination with
the project maintainers.

### Reporting channel

A private security reporting contact has **not yet been established** for
this repository. Contact the repository owner through the project's public
channels to request a private reporting method before submitting any
vulnerability details.

### What to include

A useful security report should contain:

- A clear description of the vulnerability and its impact.
- Steps to reproduce, including any required environment or configuration.
- The affected package(s) and version(s) (or commit, if pre-release).
- Proof of concept or exploit code, if available.
- Suggested remediation, if you have one.

## Handling process

1. **Acknowledgment:** The maintainer will acknowledge receipt of the
   report through the agreed private channel.
2. **Assessment:** The report will be assessed for validity, scope, and
   severity.
3. **Remediation:** If confirmed, a fix will be developed and tested
   against the affected package's test suite.
4. **Disclosure:** Public disclosure will be coordinated with the
   reporter. No fixed timeline or SLA has been established; response
   times depend on maintainer availability.

## What is out of scope

- Issues in host applications that consume A2A Forge.
- Issues in dependencies (Guzzle, Laminas, Mezzio, PHPUnit, etc.).
- Social engineering or physical access attacks.
- Issues requiring modification of the PHP runtime or operating system.
