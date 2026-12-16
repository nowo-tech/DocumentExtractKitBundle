# Document Extract Kit Bundle demo (Symfony 8.1, FrankenPHP worker, MySQL 8.4)

```bash
make up      # http://localhost:8271 (127.0.0.1 only); the entrypoint installs vendor/ and creates the schema
make setup   # composer install + database schema (again, idempotent)
make down
```

What the demo shows:

- **Home** (`/`): the sample documents (`public/samples`, copies of the bundle's test fixtures: `norma43.txt`,
  `camt053.xml` with one broken entry, `statement.ofx`), the extraction engines in cascade order
  (`EngineRegistry::all()`) and console commands to try.
- **Review pages** (`/documents`, the bundle's `ui.enabled` pages inside the demo shell): list with status filter,
  upload (document type + file), review page (source preview, extracted fields with confidence, issues,
  corrections, links to host records, approve / reject) and the JSON export of approved documents. Documents are
  processed in the uploading request (`messenger.enabled: false`).
- **Users** (form login, password `demo`): `admin` (`ROLE_ADMIN`: upload, review, approve, export) and `clerk`
  (`ROLE_CLERK`: upload and view; the bundle's guard refuses review, approval and export).
- **Malware scan**: `App\Scanner\EicarScanner` (`scanner.service`) refuses any file holding the EICAR anti-virus test
  string and accepts the rest, so the demo needs no ClamAV container (a real host uses clamd, the bundle default).
- **Engines**: Norma 43, CAMT.053, OFX parsers, CSV mappings (none configured, so unavailable), pdftotext and
  Tesseract (`spa+eng`) from the image's `poppler-utils` and `tesseract-ocr` packages. Claude is off
  (`engines.anthropic.enabled: false`, `remote.enabled: false`); no API key is configured anywhere.
- **Console** (run inside `make shell`): `bin/console nowo:document-extract:engines`,
  `nowo:document-extract:intake public/samples/norma43.txt --type=bank_statement --actor=admin`,
  `nowo:document-extract:export bank_statement json`, `nowo:document-extract:maintain`,
  `nowo:document-extract:settings`.

Configuration: `config/packages/nowo_document_extract_kit.yaml`, routes in
`config/routes/nowo_document_extract_kit.yaml`. Source files are stored under `var/document-extract`.

FrankenPHP **worker mode** is the default (`FRANKENPHP_MODE=worker` in `.env`; `classic` + `docker compose up -d` to
switch). Dev stack: WebProfiler, DebugBundle, Twig Inspector, Hot Reload (dev/test only). See
[docs/DEMO-FRANKENPHP.md](../../docs/DEMO-FRANKENPHP.md).

```bash
make test             # lint:container, lint:twig, nowo:document-extract:engines
make verify           # HTTP 200 on /
make test-e2e         # Playwright (official image), after make up: Norma 43 upload → review → approve,
                      # EICAR refused, JSON export, clerk refused
make demo-screenshots # refresh ../../docs/images/demo/*.webp
```
