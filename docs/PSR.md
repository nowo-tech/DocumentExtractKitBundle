# PSR compliance

Package: `nowo-tech/document-extract-kit-bundle` (`symfony-bundle`)

| PSR | Status | Notes |
| --- | --- | --- |
| PSR-1 / PER Coding Style (PSR-12 successor) | **Adopted** | PHP-CS-Fixer (`@PER-CS` + `@PER-CS:risky`, `@Symfony`), `make cs-check` in CI |
| PSR-4 Autoloading | **Adopted** | `Nowo\DocumentExtractKitBundle\` maps to `src/`, `Nowo\DocumentExtractKitBundle\Tests\` to `tests/` |
| PSR-3 Logger | **Adopted** | Channel `document_extract`; static messages with structured context (document id, engine, status, reason code, exception class); never document content, a file name, a key or a model answer; default audit sink |
| PSR-14 Event dispatcher | **Adopted** | Domain events are plain classes dispatched after the commit (ids, codes and figures only), at least once |
| PSR-20 Clock | **Adopted** | Leases, retry times, retention dates, idempotency windows and budget days read an injected clock (`MockClock` in tests) |
| PSR-7 / PSR-17 / PSR-18 | **Adopted** (Claude engine only) | The Anthropic SDK is given a PSR-18 client (`symfony/http-client` `Psr18Client`, with connect and total timeouts) and PSR-17 factories |
| PSR-11 Container | **N/A** | No service pulls the container; engines, types and formatters are injected as tagged iterables |
| PSR-6 / PSR-16 Cache | **N/A** | No cache and no per-request memo: settings are read on every use ([FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md)) |
| PSR-15 | **N/A** | The review pages are Symfony controllers |
