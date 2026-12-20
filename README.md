# Document Extract Kit Bundle

[![CI](https://github.com/nowo-tech/DocumentExtractKitBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/DocumentExtractKitBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/document-extract-kit-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/document-extract-kit-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/document-extract-kit-bundle.svg)](https://packagist.org/packages/nowo-tech/document-extract-kit-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/DocumentExtractKitBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/DocumentExtractKitBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Install it from [Packagist](https://packagist.org/packages/nowo-tech/document-extract-kit-bundle) and give it a star on [GitHub](https://github.com/nowo-tech/DocumentExtractKitBundle): it helps us maintain and improve the project.

**Structured data from receipts, invoices and bank statements for Symfony applications.** Upload a PDF, an image or a
bank file (Norma 43, CAMT.053, OFX, CSV); the bundle reads it with deterministic parsers, the PDF text layer, local OCR
(Tesseract) or, opt-in and capped, an AI provider (Claude) or your own engine; validates the result (sums, tax, tax
ids, IBAN, balances); queues it for human review; and exports the approved data as versioned JSON or CSV.

**Standard Symfony by default, DDD / hexagonal opt-in:** zero configuration in a standard project; the public ports are
interfaces and value objects with no Symfony, Doctrine or HTTP types, the bundle tables are mapped with PHP attributes and written
through DBAL, documents are linked to your records by reference (`SubjectRef`), and the bundle never flushes your
EntityManager.

> **Status: 0.1.0 (in development).** Pipeline, engines, validation, review pages, exports, Messenger processing,
> maintenance and GDPR tooling. 0.2 adds line corrections and a REST API ([docs/API.md](docs/API.md), [docs/ROADMAP.md](docs/ROADMAP.md)). Usage:
> [docs/USAGE.md](docs/USAGE.md).

> **Compatible with Symfony 7.4, 8.0 and 8.1** · PHP 8.2+ (Symfony 8.x requires PHP 8.4+)

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly** (kernel kept alive and not reset).

## Screenshots

Captured from the demo (`make demo-screenshots`); dark variants and the overview page are in
[`docs/images/demo/`](docs/images/demo/).

<table>
  <tr>
    <td align="center" width="33%">
      <img src="docs/images/demo/documents-light.webp" alt="Document list in the demo: status filters, export buttons and a table with upload time, type, status, confidence, issues and engine" />
      <br /><sub>Document list: status filters and exports</sub>
    </td>
    <td align="center" width="33%">
      <img src="docs/images/demo/review-light.webp" alt="Review page of a bank statement: summary, validation issues, source document, editable extracted fields with per-field confidence, linked records, approve and reject" />
      <br /><sub>Review page: issues, fields with confidence, approve or reject</sub>
    </td>
    <td align="center" width="33%">
      <img src="docs/images/demo/upload-light.webp" alt="Upload page: document type, file and optional host record references" />
      <br /><sub>Upload page</sub>
    </td>
  </tr>
</table>

## Features

- **Intake**: PDF, JPEG, PNG, WebP, GIF, TIFF, plain text, CSV and XML, sniffed from the bytes (never the file name);
  size and page limits per tenant; a **mandatory malware scan** (clamd by default, fail closed); idempotency keys for
  retried uploads; duplicates detected by SHA-256; up to 10 host records (`SubjectRef`) linked per document.
- **Engine cascade**: bank-file parsers (Norma 43, CAMT.053, OFX, configurable CSV mappings) → PDF text layer
  (`pdftotext`) → local OCR (`pdftoppm` + `tesseract`) → remote engines. The cascade stops at the first result
  without validation errors at or above `routing.accept_confidence`; text read by one engine is handed to the next.
- **Claude engine** (opt-in): official `anthropic-ai/sdk`, structured output against the document type's JSON schema,
  default model `claude-haiku-5-5`. Remote engines run only with the global kill switch on, the tenant opted in and the
  budget guard granting the call.
- **Local vision model engine** (opt-in, 0.2): a model you run yourself behind an OpenAI-compatible endpoint reads
  the document as page images and answers the type's JSON schema; gated like a remote engine (the budget skippable for
  a free model), every call checked by a dedicated outbound URL guard (private addresses only with an env-only switch,
  the checked address pinned, no redirects, size and time caps), the answer refused unless it has exactly the schema's
  shape.
- **Your own engines**: implement `DocumentExtractorInterface` (or extend `AbstractDocumentExtractor`); it is
  autoconfigured with the `nowo_document_extract_kit.extractor` tag. Engines your host already meters (an AI gateway)
  skip the bundle's budget guard.
- **Document types**: `receipt`, `invoice`, `bank_statement`, `transfer_receipt`, `card_statement`, `utility_bill`,
  `purchase_order`, `delivery_note`, or your own `DocumentTypeInterface`. Deterministic validation with issue codes and a per-field confidence (0..1,
  three decimals). Card numbers are masked to their last four digits in every type; a Norma 43 file with several
  accounts gives one extraction per account.
- **Three-way match** (opt-in, 0.2.1): invoices, purchase orders and delivery notes of the same order and supplier are
  proposed to each other with their line issues, for a reviewer to confirm or reject; nothing is approved by it.
- **Budget**: `ExtractionBudgetGuardInterface` reserves before every metered remote call and settles or releases after
  it; the default guard caps calls and pages per tenant and UTC day. A denial defers the document, never fails it.
- **Usage events**: `ExtractionUsageRecorded` after **every** engine call (usage id, attempt, latency, tokens, cost in
  micros with its ISO 4217 currency), at least once: dedupe on `usageId`.
- **Review pages** (opt-in, UiKit + FormKit): list, upload, review with the source preview (strict CSP), corrections,
  approve / reject, link / unlink host records, exports.
- **Party matching**: your `PartyResolverInterface` suggests up to five host records per party (`tax_id_exact`,
  `iban_exact`, `email_exact`, `name_similar`); labels are asked at view time and never stored.
- **Exports**: JSON (versioned envelope) and CSV (`header`, `lines`, `taxes`, `movements` tables; delimiter, decimal
  separator and BOM per tenant), or your own formatter.
- **Asynchronous processing**: Symfony Messenger (`ProcessExtraction`, id only, `DelayStamp` for retries), or
  synchronous in the uploading request (the default; enable Messenger with an async transport in production).
- **Maintenance**: purge source files and extracted data past retention (a tombstone row stays), re-queue stalled or
  expired-lease documents and due budget deferrals, forget day-old idempotency keys.
- **GDPR**: export and erase by actor, host record, party (tax id, IBAN or e-mail, stored as keyed hashes when `party_keys` is on), document or
  tenant; `DocumentErased` event.
- **Audit**: every upload, source view, correction, decision, link, export, erasure, remote call and refusal goes to a
  PSR-3 log channel, to the AuditKit action log when installed, or to your own sink.
- **Optional encryption at rest** of the extracted data through `PayloadCipherInterface`.
- **Multi-tenant**: opaque `TenantId` on every call; `tenant.required` refuses work without a tenant.

## Installation

```bash
composer require nowo-tech/document-extract-kit-bundle
```

Then create the tables and install the OCR tools you need. See [docs/INSTALLATION.md](docs/INSTALLATION.md).

## Requirements

- PHP >= 8.2, < 8.7 (Symfony 8.x needs PHP 8.4+) with `dom`, `fileinfo`, `json`, `libxml`, `mbstring`
- Symfony 7.4, 8.0 or 8.1
- Doctrine DBAL 3.8+ / 4 and ORM 3.7+ with DoctrineBundle
- `nowo-tech/transaction-contract` ^1.1, `nowo-tech/transaction-doctrine` ^1.10.1,
  `nowo-tech/runtime-setting-contract` ^1.1 (installed with the bundle)
- A clamd daemon (or your own `MalwareScannerInterface`)
- `poppler-utils` `pdfinfo` to take PDFs in (page count). Optional: `pdftotext`, `pdftoppm` and `tesseract` with its
  language packs, `prlimit` (util-linux, memory cap of the programs); `anthropic-ai/sdk` ^1.21
  with `symfony/http-client` and `nyholm/psr7` (Claude engine); `symfony/http-client` and
  `nowo-tech/outbound-url-guard-bundle` ^1.6 (local vision model engine); `symfony/messenger`; `nowo-tech/ui-kit-bundle` ^2.82,
  `nowo-tech/form-kit-bundle` ^2.25.1, `symfony/security-bundle`, `symfony/form`, `symfony/validator`,
  `symfony/security-csrf` (review pages); `nowo-tech/audit-kit-bundle` ^2.1

## Configuration

```yaml
# config/packages/nowo_document_extract_kit.yaml
nowo_document_extract_kit:
    scanner:
        clamd:
            dsn: '%env(CLAMD_DSN)%'          # unix:///run/clamav/clamd.ctl or tcp://clamav:3310
    security:                                # also lock the path with access_control in security.yaml
        access_roles: [ROLE_USER]
        review_roles: [ROLE_ACCOUNTING]
    ui:
        enabled: true
```

```yaml
# config/routes/nowo_document_extract_kit.yaml
nowo_document_extract_kit:
    resource: .
    type: nowo_document_extract_kit
```

Every key, its default and every replaceable port: [docs/CONFIGURATION.md](docs/CONFIGURATION.md).

## Demo

`demo/symfony8` (Symfony 8.1, FrankenPHP worker mode, MySQL 8.4, http://localhost:8271): local engines only, the
Claude engine disabled. `make -C demo/symfony8 up`, then `make test-e2e` for the Playwright run. See
[docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md).

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [REST API](docs/API.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)
- [Roadmap](docs/ROADMAP.md)

### Additional documentation

- [Architecture](docs/ARCHITECTURE.md)
- [Concurrency](docs/CONCURRENCY.md)
- [Privacy](docs/PRIVACY.md)
- [FrankenPHP worker audit](docs/FRANKENPHP-WORKER-AUDIT.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [PSR compliance](docs/PSR.md)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)

## Tests and coverage

```bash
make test               # PHPUnit in Docker
make test-coverage-100  # fails below 100 % of src/
make test-with-db       # Database suite on MySQL 8.4, MariaDB 11.4 and PostgreSQL 17
make release-check      # every gate, demo included
```

- PHP: 100 % of `src/` (gate in CI).
- TS/JS: N/A (no front-end sources).
- Python: N/A.
- Database suite on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 17 in CI, concurrency tests included
  ([docs/CONCURRENCY.md](docs/CONCURRENCY.md)); a FrankenPHP worker-mode test serves many requests of different users
  and tenants on one kernel.

## License

MIT. See [LICENSE](LICENSE).

## Author

Created by [Héctor Franco Aceituno](https://github.com/HecFranco) at [Nowo.tech](https://nowo.tech).
