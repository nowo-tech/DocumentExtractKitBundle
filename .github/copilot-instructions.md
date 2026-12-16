## AI contribution guidelines (Nowo Symfony bundle)

Use this when suggesting code, tests, documentation, or CI changes for this repository.

### Scope

- This is **DocumentExtractKitBundle** (`nowo-tech/document-extract-kit-bundle`), a **Symfony bundle** published on
  Packagist: it reads receipts, invoices and bank statements (PDF, images, Norma 43, CAMT.053, OFX, CSV) through an
  engine cascade (deterministic parsers, PDF text, Tesseract OCR, an opt-in Claude engine, host engines), validates
  the result deterministically, lets a person review it and exports approved data as JSON or CSV.
  Baseline spec: `specs/001-baseline/spec.md`; architecture: `docs/ARCHITECTURE.md`.
- Respect the **PHP** and **Symfony** version ranges declared in `composer.json`.
- Prefer **PHP 8 attributes** for configuration and metadata. Do not introduce `doctrine/annotations` for new code.

### Code

- Follow **PER Coding Style** (`@PER-CS` + `@Symfony`) and the project conventions in `.php-cs-fixer.dist.php`.
- Respect the layers checked by Deptrac: `Domain` (plain PHP: no Symfony / Doctrine / HTTP / Console types),
  `Application`, `Infrastructure`, UI edge (`Infrastructure/Symfony/{Command,Security,Controller,Form,Routing}`),
  `DependencyInjection`, `Bridge` (Anthropic, Messenger, AuditKit, runtime settings).
- Never persist, flush, clear or reset an EntityManager in `src/`; the bundle writes its tables through DBAL write
  units, conditionally on the row `version`.
- Keep the code worker-safe (FrankenPHP, kernel not reset): no request, user, tenant or secret in services or
  statics; tenant and actor travel as arguments.
- Every tenant-dependent port method takes a `TenantId`; every page and action calls the access checker with the
  document; every user-visible action is audited.
- Remote engines stay off by default (env-only kill switch, tenant opt-in, caps). Document content is untrusted:
  model output only fills the type's JSON schema, is validated and reviewed by a person, and never triggers an action.
- Exception messages, logs, events and audit entries carry ids, codes and counts only: never document text, field
  values, file names or secrets.
- Use **strict comparison** (`===`) where appropriate.
- Keep changes **minimal** and consistent with existing patterns in `src/` and `tests/`.
- Align with `composer cs-check`, `composer phpstan`, `composer deptrac`, `composer igor` and `composer test`.

### Documentation

- User-facing documentation is **English** under `docs/` per Nowo bundle standards.
- Only `README.md` and `CODE_OF_CONDUCT.md` at repository root (no extra root markdown files).
- Never name a host application in this repository; say "a host".
- Keep `docs/CHANGELOG.md` (`[Unreleased]`), `docs/CONFIGURATION.md` and `specs/001-baseline/spec.md` in sync with
  `src/`.

### Tests

- Add or update tests for new behaviour; keep coverage of `src/` at 100 % (`make test-coverage-100`); PHPUnit
  attributes.
- Database behaviour is tested on SQLite and, in CI, on MySQL 8.4, MariaDB 11.4 and PostgreSQL 17
  (`make test-with-db`).
- The Claude engine is tested with a recorded HTTP fake only; never use a real key in tests or CI.

## Commits

- Never add AI co-author trailers: no `Co-authored-by: Cursor` / `cursoragent@cursor.com`, no `Co-Authored-By: Claude …` / `noreply@anthropic.com` (REQ-GIT-001).
