# Spec-driven development

This document is the single entry point for **what DocumentExtractKitBundle guarantees**, **how it is proven** and **which
`REQ-*` anchors** the Makefile and CI carry. There is no separate executable spec language: **PHPUnit**, **PHPStan**
and **Deptrac** are the normative proof alongside the prose.

## Table of contents

- [Layers kept in sync](#layers-kept-in-sync)
- [User stories](#user-stories)
- [Bundle functional scope](#bundle-functional-scope)
- [Validating the functional spec](#validating-the-functional-spec)
- [Requirement identifiers](#requirement-identifiers)
- [Contributor workflow](#contributor-workflow)
- [Relationship to Engram](#relationship-to-engram)
- [GitHub Spec Kit](#github-spec-kit)
- [See also](#see-also)

## Layers kept in sync

| Layer | Role | Where |
| --- | --- | --- |
| Design contract | Engines, routing, document types, ports, storage, access, budget, privacy, slices; answers Q-DX-1..12 and the 0.1.0 deviations | Kept by the maintainers outside the package; the deviations are listed in [CHANGELOG.md](CHANGELOG.md) and [UPGRADING.md](UPGRADING.md) |
| GitHub Spec Kit baseline | Feature spec (user scenarios, `FR-*`, `SC-*`, non-goals) and the 100 % code inventory of `src/` | [`specs/001-baseline/spec.md`](../specs/001-baseline/spec.md), [`specs/001-baseline/code-inventory.md`](../specs/001-baseline/code-inventory.md), manual in [SPEC-KIT.md](SPEC-KIT.md) |
| Product behaviour | What integrating applications may rely on | [USAGE.md](USAGE.md), [CONFIGURATION.md](CONFIGURATION.md), [INSTALLATION.md](INSTALLATION.md), [ARCHITECTURE.md](ARCHITECTURE.md), [SECURITY.md](SECURITY.md), [PRIVACY.md](PRIVACY.md), [CONCURRENCY.md](CONCURRENCY.md) |
| Traceability anchors | Stable `REQ-*` ids in the Makefile and CI, so PRs and issues can cite tooling behaviour | [Requirement identifiers](#requirement-identifiers) |
| Change management | Consumer-facing deltas | [CHANGELOG.md](CHANGELOG.md), [UPGRADING.md](UPGRADING.md), [RELEASE.md](RELEASE.md) |

Every change that adds, moves or removes a source file updates the baseline spec, the code inventory and the integrator
docs in the same pull request.

## User stories

| ID | Story | Scope | Integrator docs |
| --- | --- | --- | --- |
| US-01 | **As an** integrator, **I want** to take in a receipt, invoice or bank statement for one of my records with one call **so that** uploads are scanned, limited, deduplicated and idempotent without my own plumbing. | `IntakeService`, `IntakeRequest`, `SubjectRef`, scanner and store ports | [USAGE.md](USAGE.md#taking-a-document-in) |
| US-02 | **As an** operator, **I want** documents read by free local engines first and by a remote AI provider only when allowed and within budget **so that** no document leaves the host without opt-in and costs stay capped. | Engine cascade, routing, tenant policy, budget guard, usage events | [USAGE.md](USAGE.md#budget-guard), [CONFIGURATION.md](CONFIGURATION.md#remote-engines-and-budget) |
| US-03 | **As an** integrator, **I want** to plug in my own engine (for example over my AI gateway) and my own document types **so that** the bundle reads what my application needs with my own metering. | `DocumentExtractorInterface`, `AbstractDocumentExtractor`, `DocumentTypeInterface`, tags | [USAGE.md](USAGE.md#writing-an-engine) |
| US-04 | **As a** reviewer, **I want** to see the source next to the extracted fields with validation issues and suggested records, correct, link and approve or reject **so that** only checked data reaches my books. | Review pages, `ReviewService`, validation, party resolver, subject access | [USAGE.md](USAGE.md#review-pages) |
| US-05 | **As a** consumer of approved data, **I want** typed approved documents, after-commit events and JSON / CSV exports **so that** billing, expenses or accounting can use them safely. | `ExtractionReaderInterface`, events, `ExportService` | [USAGE.md](USAGE.md#reading-approved-documents), [USAGE.md](USAGE.md#exports) |
| US-06 | **As a** security and privacy owner, **I want** per-document access checks, audit, retention, optional encryption at rest and GDPR export / erasure **so that** personal and financial data is handled lawfully. | Access checker, audit sink, maintenance, payload cipher, `PersonalData` | [SECURITY.md](SECURITY.md), [PRIVACY.md](PRIVACY.md) |
| US-07 | **As a** platform maintainer, **I want** worker-mode safety, safe writes under contention and leases on processing **so that** the bundle runs on a kept-alive kernel next to live traffic and never starts a paid call twice. | Stateless services, write units, versioned updates, processing lease | [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md), [CONCURRENCY.md](CONCURRENCY.md) |

## Bundle functional scope

**Goal:** structured, validated and human-reviewed data from receipts, invoices and bank statements in Symfony
applications, read by deterministic parsers and local OCR first and by an AI provider only with opt-in and a budget.

**In scope (0.1.0):** intake (sniffing, limits, mandatory malware scan, idempotency, duplicates, subject links),
bank-file parsers (Norma 43, CAMT.053, OFX, CSV mappings), PDF text, Tesseract OCR, the Claude engine, host engines,
receipt / invoice / bank statement types with deterministic validation, party matching, the review pages (UiKit +
FormKit), JSON and CSV export, events (including per-call usage), Messenger processing, budget guard, maintenance
(retention, re-queue), GDPR export / erasure, audit sink with AuditKit bridge, runtime settings, optional payload
encryption, console commands, translations.

**Explicit non-goals:** bookkeeping, payments or creating host records (the bundle stores references and suggests
matches only); fetching documents from URLs or mailboxes; training or fine-tuning models; engines whose provider may
train on submitted data; a REST API in 0.1 (planned for 0.2.0, [ROADMAP.md](ROADMAP.md)).

**Not in the Packagist API:** `tests/`, `demo/`, `specs/`, `.specify/`, `.cursor/` (excluded from the archive) and the
`@internal` classes (`ExactText`). The demo is illustrative only.

## Validating the functional spec

```bash
make test-coverage-100   # PHPUnit (Unit, Integration, Database on SQLite) + 100 % of src/
make test-with-db        # Database suite on MySQL 8.4 (REQ-TEST-005); CI adds MariaDB 11.4 and PostgreSQL
make phpstan igor        # PHPStan level max + FrankenPHP worker rulesets, Igor worker-state audit
composer deptrac         # layer rules (REQ-ARCH-002)
composer qa              # cs-check + test
make qa                  # the same in the container
make release-check       # the whole pre-release chain
```

Coverage floor: **100 %** of `src/`. Any behaviour change ships with tests under `tests/`.

## Requirement identifiers

| `REQ-*` | Where | Meaning |
| --- | --- | --- |
| REQ-MAKE-001 / 002 | `Makefile` (`help`, `ensure-up`, `release-check`) | Standard targets, sequential release chain |
| REQ-MAKE-007 | `Makefile` `down-dev` | Stop without removing volumes |
| REQ-MAKE-008 | `Makefile` `update-deps` | Bundle then demo dependency updates (optional monorepo include) |
| REQ-MAKE-010 | `Makefile` `COMPOSE_BIN` | Docker Compose V2 first |
| REQ-MAKE-004 / REQ-I18N-002 | `Makefile` `validate-translations` | YAML syntax and key parity of the locales |
| REQ-TEST-003 / 006 | `Makefile` `test-coverage-100`, `coverage-check` | 100 % gate |
| REQ-TEST-005 | `Makefile` `test-with-db`, `test-coverage-with-db` | Database suite on a server |
| REQ-TEST-011 | `Makefile` `demo-smoke`; CI "Demo smoke" | Demo boots, HTTP 200 |
| REQ-DEMO-013 | `Makefile` `test-e2e`, `demo-screenshots`; `e2e.yml` | Playwright e2e and README screenshots |
| REQ-CS-001 | `Makefile` `validate-phpdoc` | PHPDoc on every class and public method |
| REQ-CS-008 | `Makefile` `igor` | Igor worker-state audit |
| REQ-ARCH-002 | `deptrac.yaml`, `composer deptrac` | Layer dependencies |
| REQ-TWIG-004 / 005 | `Makefile` `check-twig-extra`, `check-no-raw-html-form` | Twig Extra in Twig demos; no raw form tags |
| REQ-REL-003 | `Makefile` `check-open-prs` | No open PRs left at release |
| REQ-GIT-001 | `Makefile` `setup-hooks`, `check-no-cursor-coauthor`, `strip-cursor-coauthor-from-history`; CI job "Git history" | No agent co-author trailers |
| REQ-RUNTIME-003 | CI job "Databases" | Real-database concurrency suite |

When scripted behaviour changes, update the matching anchor comment and this table in the same pull request.

## Contributor workflow

1. **Clarify** the behaviour against the design contract and the baseline spec (add or adjust `US-*`, `FR-*`, `SC-*`
   first).
2. **Implement with tests**: a failing test first where practical; keep the 100 % gate, PHPStan, Deptrac, Igor and
   the worker test green.
3. **Anchor scripts**: tooling changes keep or add their `REQ-*` comment.
4. **Ship integrator docs**: USAGE / CONFIGURATION / SECURITY / PRIVACY / CHANGELOG / UPGRADING whenever behaviour or
   configuration changes; refresh `specs/001-baseline/code-inventory.md` when `src/` files change.

## Relationship to Engram

[ENGRAM.md](ENGRAM.md) covers the organisation-wide plane (Engram MCP memory, `.cursor/mcp.json`, checklist hygiene).
This document covers the product plane (behaviour and traceability). Neither replaces the other; Engram points here
for local `REQ-*` traceability.

## GitHub Spec Kit

The repository is initialised for GitHub Spec Kit (`specify init --here --force --integration cursor-agent --script
sh`; `.specify/`, Cursor Agent skills in `.cursor/skills/speckit-*`). The full manual (install, initialise, navigate
`.specify/` vs `specs/`, skills) is [SPEC-KIT.md](SPEC-KIT.md). The baseline lives in
[`specs/001-baseline/`](../specs/001-baseline/): `spec.md` (scenarios, requirements, success criteria) and
`code-inventory.md` (every file of `src/` mapped to `FR-*`). Keep the inventory aligned with `src/` in every pull
request that adds, moves or removes a source file.

## See also

- [GitHub Spec Kit](SPEC-KIT.md) · [Baseline spec](../specs/001-baseline/spec.md)
- [Usage](USAGE.md) · [Configuration](CONFIGURATION.md) · [Installation](INSTALLATION.md)
- [Contributing](CONTRIBUTING.md) · [Release](RELEASE.md)
- [Demo with FrankenPHP](DEMO-FRANKENPHP.md) · [FrankenPHP worker audit](FRANKENPHP-WORKER-AUDIT.md)
