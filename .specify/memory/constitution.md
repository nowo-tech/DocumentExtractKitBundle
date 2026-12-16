# DocumentExtractKitBundle Constitution

## Core Principles

### I. Documented integrator contract
Product behaviour lives in `specs/001-baseline/spec.md` (the 0.1.0 baseline: owner answers Q-DX-1 … 12 of
2026-12-16, the host port-shape review folded into 0.1.0, and the accepted deviations), `docs/SPEC-DRIVEN-DEVELOPMENT.md`
and the integrator docs (`USAGE.md`, `CONFIGURATION.md`, `ARCHITECTURE.md`, `SECURITY.md`, `PRIVACY.md`,
`CONCURRENCY.md`). The code is the reference for 0.1.0; demos are illustrative unless promoted in the spec.

### II. Spec-first, test-proven
PHPUnit, PHPStan (level max, FrankenPHP rulesets), Deptrac and Igor are the mechanical proof. Behavioural changes
require tests; the coverage of `src/` stays at 100 %. Database behaviour is proven on SQLite, MySQL, MariaDB and
PostgreSQL, races with two connections.

### III. Spec traceability
Every functional requirement of the baseline spec names the code that implements it. New behaviour, ports or
configuration update the spec and `docs/CHANGELOG.md` (`[Unreleased]`) in the same pull request.

### IV. Cursor + Spec Kit
GitHub Spec Kit is initialized with **Cursor Agent** (`cursor-agent`, scripts `sh`). Skills live in
`.cursor/skills/speckit-*`.

### V. Symfony compatibility
Follow the PHP (`>=8.2 <8.7`) and Symfony (`^7.4 || ^8.0`) ranges of `composer.json` and the README badges.

### VI. Standard by default, DDD opt-in
Works out of the box in a standard Symfony project (role-based access, default resolvers, filesystem store, clamd,
configuration-backed settings); usable from a strict DDD / hexagonal host (every port aliased to host services, XML
mapping, separate entity manager). Public contracts are interfaces and value objects without Symfony, Doctrine or
HTTP types; every tenant-dependent method takes a `TenantId`; layers are checked by Deptrac.

### VII. A person decides, the model proposes
Document content is untrusted. Engines only propose values that fill a document type's JSON schema; the bundle
normalises and validates them deterministically and a person approves or rejects. Model output never chooses an
action, a tool or a host record. Remote engines are off by default: an env-only kill switch, a per-tenant opt-in, a
page cap and a budget reservation must all allow a call. Engines whose terms allow training on submitted data are
never offered.

### VIII. Private, audited, fail closed
Every upload is malware-scanned before it is stored; a scanner error refuses it. Access is checked per document for
every page, download, export row and duplicate reuse; another tenant's document answers 404. Every action is audited.
Logs, exceptions, events and audit entries carry ids, codes and counts only. Retention purges sources and extracted
data; GDPR export and erasure cover actors, host records, parties, documents and tenants.

### IX. Exact writes, worker-safe
The bundle writes through DBAL write units, conditionally on the row version, and never persists, flushes, clears or
resets an entity manager. Events follow the commit and are at least once (dedupe on `eventId` / `usageId`). FrankenPHP
worker mode with the kernel kept alive and not reset: no request, user, tenant or secret state in services, no memo.

## Governance
Amendments update this file, the baseline spec when principles affect behaviour, and `docs/CHANGELOG.md` when
consumer-visible.

**Version**: 1.0.0 | **Ratified**: 2026-12-16 | **Last Amended**: 2026-12-16
