# Installation

## Table of contents

- [Require the package](#require-the-package)
- [Twig Extra](#twig-extra)
- [Register the bundle](#register-the-bundle)
- [System tools](#system-tools)
  - [Malware scanner](#malware-scanner)
  - [OCR and PDF text](#ocr-and-pdf-text)
- [Supported databases](#supported-databases)
- [Create the tables](#create-the-tables)
  - [Table prefix](#table-prefix)
  - [Tables and columns](#tables-and-columns)
- [Optional packages](#optional-packages)
- [Review pages](#review-pages)
- [First document](#first-document)

## Require the package

```bash
composer require nowo-tech/document-extract-kit-bundle   # also installs twig/extra-bundle and twig/string-extra

# optional, by feature
composer require symfony/messenger                                  # asynchronous processing
composer require anthropic-ai/sdk symfony/http-client nyholm/psr7   # Claude engine
composer require nowo-tech/ui-kit-bundle nowo-tech/form-kit-bundle \
    symfony/security-bundle symfony/form symfony/validator symfony/security-csrf   # review pages
composer require nowo-tech/audit-kit-bundle                         # audit trail in the action log
```

## Twig Extra

The bundle ships Twig templates (the opt-in review pages), so it requires `twig/extra-bundle` and `twig/string-extra`
(REQ-TWIG-004). A host that renders `@NowoDocumentExtractKitBundle/...` templates needs the same stack and
`Twig\Extra\TwigExtraBundle\TwigExtraBundle` in `config/bundles.php` (Flex does both). `make check-twig-extra`, part of
`make release-check`, checks the package and the demo.

## Register the bundle

Symfony Flex registers it for every environment and copies a minimal `config/packages/nowo_document_extract_kit.yaml`
(the recipe lives in `.symfony/recipe/`, REQ-RECIPE-001). Without Flex, add it to `config/bundles.php`:

```php
return [
    // ...
    Doctrine\Bundle\DoctrineBundle\DoctrineBundle::class                      => ['all' => true],
    Nowo\DocumentExtractKitBundle\NowoDocumentExtractKitBundle::class         => ['all' => true],
];
```

DoctrineBundle must be registered: the bundle prepends a read-only mapping of its tables (named
`NowoDocumentExtractKitBundle`, PHP attributes) to the entity manager named in `doctrine.entity_manager` (the default
one when unset), so your schema tool and your migrations see the tables. No configuration file is required: every key
is optional ([CONFIGURATION.md](CONFIGURATION.md)).

## System tools

### Malware scanner

Every upload is scanned before it is stored or read, and an upload without a clean verdict is refused
(`DOCX_001`, reason `infected` or `scan_failed`). The default scanner talks to **clamd**:

```yaml
nowo_document_extract_kit:
    scanner:
        clamd:
            dsn: '%env(CLAMD_DSN)%'   # unix:///run/clamav/clamd.ctl (default) or tcp://clamav:3310
```

To use another scanner (an antivirus service, your object storage's own verdict), alias `scanner.service` to your
`MalwareScannerInterface` ([USAGE.md](USAGE.md#malware-scanner)).

### OCR and PDF text

The local engines run external programs. Each engine is skipped (not an error) while its binary is missing. Intake
needs `pdfinfo` (poppler-utils) to count PDF pages: without it every PDF upload is refused (`DOCX_001` reason
`pages`). `prlimit` (util-linux) applies the memory cap of the programs (`engines.memory_limit`); without it the cap
is skipped.

| Engine | Programs | Debian / Ubuntu | Alpine |
| --- | --- | --- | --- |
| intake of PDFs (page count), OCR page sizes | `pdfinfo` | `apt-get install poppler-utils` | `apk add poppler-utils` |
| memory cap of every program | `prlimit` | `apt-get install util-linux` | `apk add util-linux-misc` |
| `pdf_text` (PDF text layer) | `pdftotext` | `apt-get install poppler-utils` | `apk add poppler-utils` |
| `tesseract` (OCR of images and scanned PDFs) | `tesseract`, `pdftoppm` | `apt-get install tesseract-ocr tesseract-ocr-spa poppler-utils` | `apk add tesseract-ocr tesseract-ocr-data-spa poppler-utils` |

The OCR languages default to `spa+eng` (`engines.tesseract.languages`); install the matching language packs. Binary
paths are env-only settings (`engines.pdf_info.binary`, `engines.pdf_text.binary`, `engines.tesseract.binary`,
`engines.tesseract.pdftoppm`, `engines.prlimit`).
The bank-file parsers (Norma 43, CAMT.053, OFX, CSV mappings) need nothing outside PHP.

## Supported databases

| Database | Notes |
| --- | --- |
| MySQL 8.4 | Identifier columns get `utf8mb4_0900_bin` (binary, NO PAD) through the mapping listener |
| MariaDB 11.4 | Identifier columns get `utf8mb4_nopad_bin` |
| PostgreSQL 17 | Text compares exactly by default |
| SQLite | Development and tests |

The tables live on the connection of the entity manager named in `doctrine.entity_manager`. Every write goes through
DBAL in a `nowo-tech/transaction-doctrine` write unit ([CONCURRENCY.md](CONCURRENCY.md)).

## Create the tables

The bundle ships no migrations. The tables are mapped (read-only entities), so the usual tools create them:

```bash
# Doctrine Migrations
bin/console doctrine:migrations:diff
bin/console doctrine:migrations:migrate

# or, in development
bin/console doctrine:schema:update --dump-sql
bin/console doctrine:schema:update --force
```

With several entity managers, pass `--em=<name>` (the one in `doctrine.entity_manager`). Check the generated SQL
before running it: on MySQL / MariaDB the identifier columns must carry the binary collation.

### Table prefix

`doctrine.table_prefix` (default `nowo_`, `^[a-z][a-z0-9_]{0,15}$` or empty) is applied to the mapping (tables and
index names) **and** to every DBAL statement of the bundle, so both always agree. With the default prefix the tables
are `nowo_document_extraction`, `nowo_document_extraction_subject`, `nowo_document_extraction_party_key`,
`nowo_document_extraction_line`, `nowo_document_extraction_movement`, `nowo_document_extraction_order_key`,
`nowo_document_extraction_match` (0.2.1) and `nowo_document_extract_usage`. Changing the
prefix of an installed application means renaming the tables in a migration.

### Tables and columns

`<prefix>document_extraction`, one row per extraction (see [ARCHITECTURE.md](ARCHITECTURE.md#data-model)):

| Column | Type | Notes |
| --- | --- | --- |
| `id` | string(36), PK | UUID v7 |
| `tenant`, `document_type`, `status`, `version` | string(128), string(32), string(16), integer | `version` is the optimistic-concurrency counter |
| `source_ref`, `media_type`, `size_bytes`, `sha256`, `pages` | | The stored source file (opaque reference) |
| `uploaded_by`, `reviewed_by`, `reviewed_at` | string(128) | Actor ids (personal data) |
| `engine`, `model`, `confidence` | string(32), string(64), decimal(4,3) | The engine that won |
| `payload`, `issues`, `field_confidence`, `party_matches` | text, nullable | JSON, or ciphertext with a payload cipher |
| `failure`, `attempts`, `retry_after`, `claimed_at` | | Pipeline state and processing lease |
| `duplicate_of`, `idempotency_key` | string(36), string(64), nullable | Unique `(tenant, uploaded_by, idempotency_key)` |
| `region`, `retention` | string(32), string(64), nullable | What a remote engine stated |
| `source_purge_after`, `source_purged_at`, `data_purge_after`, `data_purged_at` | datetime, nullable | Retention |
| `created_at`, `updated_at` | datetime | UTC |

`<prefix>document_extraction_subject` (`extraction_id`, `subject_type`, `subject_id`, `tenant`; lookup index on
`tenant, subject_type, subject_id`), `<prefix>document_extraction_party_key` (`extraction_id`, `party_key` SHA-256,
`tenant`), `<prefix>document_extraction_line` and `<prefix>document_extraction_movement` (query copies of invoice /
receipt lines and statement movements, decimal(19,4); not written when a payload cipher is configured) and
`<prefix>document_extract_usage` (`tenant`, `usage_day`, `calls`, `pages`: the default budget guard's counters).
From 0.2.1, `<prefix>document_extraction_order_key` (`extraction_id` PK, `tenant`, `document_type`, `order_key`
HMAC-SHA256 under `three_way_match.key_secret`; lookup index on `tenant, order_key`) and `<prefix>document_extraction_match` (`extraction_id`, `related_id`
composite PK with the lower id first, `tenant`, `extraction_type`, `related_type`, `decision`, `result` JSON of issue
codes and line positions, `decided_at`, `created_at`, `updated_at`; indexes on `tenant, extraction_id` and
`tenant, related_id`) hold the three-way match; every string column is exact (binary collation on MySQL / MariaDB).

## Optional packages

| Package | What it adds | Switch |
| --- | --- | --- |
| `symfony/messenger` | Processing in a worker (`ProcessExtraction`) | `messenger.enabled: true` + a route to an async transport |
| `anthropic-ai/sdk` ^1.21 + `symfony/http-client` + `nyholm/psr7` | The Claude engine | `engines.anthropic.enabled: true` (and `remote.enabled`, tenant opt-in, budget) |
| `nowo-tech/ui-kit-bundle` ^2.82, `nowo-tech/form-kit-bundle` ^2.25.1, `symfony/security-bundle`, `symfony/form`, `symfony/validator`, `symfony/security-csrf` | The review pages | `ui.enabled: true` + the routes below |
| `nowo-tech/audit-kit-bundle` ^2.1 | Audit entries in the action log | `audit.auditkit: true` (default); used only when its recorder service exists |
| `nowo-tech/runtime-env-bundle` or `nowo-tech/instance-settings-bundle` | Settings and the API key served from the database (encrypted) | `runtime.<setting>.source: db` or `db_then_env` |

A switch whose package is missing fails the container build with a message naming the package.

## Review pages

```yaml
# config/routes/nowo_document_extract_kit.yaml
nowo_document_extract_kit:
    resource: .
    type: nowo_document_extract_kit
```

The loader registers the pages under `ui.path_prefix` (default `/document-extract`), named
`nowo_document_extract_kit_<page>`: `index`, `upload`, `show`, `source`, `correct`, `approve`, `reject`, `link`,
`unlink`, `export`. The import stays valid while `ui.enabled` is false (no route is added). Put the prefix behind your
firewall as well:

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/document-extract, roles: IS_AUTHENTICATED_FULLY }
```

The pages require CSRF protection (`framework.csrf_protection` and `framework.form.csrf_protection`); the build fails
without it.

## First document

```bash
bin/console nowo:document-extract:engines                       # which engines exist and are available
bin/console nowo:document-extract:intake var/invoice.pdf --type=invoice
bin/console nowo:document-extract:process <id>                  # only needed with Messenger and no worker running
```

Without Messenger the document is processed in the same command (or the same upload request). Open
`/document-extract/<id>` to review it, or read it from PHP ([USAGE.md](USAGE.md)). Schedule
`nowo:document-extract:maintain` (for example every 15 minutes) for retention and re-queueing.
