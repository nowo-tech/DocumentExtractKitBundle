# Demo with FrankenPHP (worker mode)

## Table of contents

- [Run it in development](#run-it-in-development)
- [What the demo shows](#what-the-demo-shows)
- [Run it in production mode](#run-it-in-production-mode)
- [Services](#services)
- [PHP version policy](#php-version-policy)
- [Worker and classic mode](#worker-and-classic-mode)
- [Development tools](#development-tools)
- [Bundle registration](#bundle-registration)
- [Makefile targets](#makefile-targets)
- [Timeouts](#timeouts)
- [Troubleshooting](#troubleshooting)

## Run it in development

```bash
make -C demo/symfony8 up      # http://localhost:8271 (bound to 127.0.0.1); last line: "Demo started at: http://localhost:8271"
make -C demo/symfony8 setup   # composer install + database schema
make -C demo/symfony8 down
```

From the repository root: `make -C demo up-symfony8` does the same, `make demo-smoke` boots the demo and expects HTTP
200 on `/` (REQ-TEST-011), `make test-e2e` runs the Playwright suite against the running demo and
`make demo-screenshots` refreshes `docs/images/demo/*.webp`.

## What the demo shows

`demo/symfony8` is a small Symfony 8.1 application with the review pages enabled:

- **Local engines only**: the bank-file parsers (Norma 43, CAMT.053, OFX, CSV mappings), the PDF text layer
  (`pdftotext`) and OCR (`tesseract`). The Claude engine is **disabled** (`engines.anthropic.enabled: false`,
  `remote.enabled: false`): no document leaves the container and no API key is needed.
- **Review pages** under `/document-extract`: upload a receipt, an invoice or a bank statement, watch it reach
  `pending_review`, correct fields next to the source preview, link it to a demo record, approve or reject, export JSON
  or CSV.
- **Sign-in** with the demo's in-memory users (see the demo's `config/packages/security.yaml`); the login form uses the
  FormKit `demo` profile.
- **Console** (inside `make -C demo/symfony8 shell`): `bin/console nowo:document-extract:engines`,
  `nowo:document-extract:intake <file> --type=invoice`, `nowo:document-extract:settings`,
  `nowo:document-extract:export invoice csv`, `nowo:document-extract:maintain`.

## Run it in production mode

The image is the same; the environment decides:

1. Copy `.env.example` to `.env` and set `APP_ENV=prod`, `APP_DEBUG=0`, `FRANKENPHP_MODE=worker` and a real
   `DATABASE_URL`.
2. Install without dev packages and warm the cache:

   ```bash
   docker compose run --rm --no-deps --entrypoint composer php install --no-dev --optimize-autoloader --no-interaction
   docker compose run --rm --no-deps --entrypoint php php bin/console cache:warmup --env=prod
   ```

3. Start it: `docker compose up -d`. The entrypoint keeps `docker/frankenphp/Caddyfile` (worker mode). Hot Reload, Twig
   Inspector, the Web Profiler and the Debug bundle are registered for `dev` / `test` only.
4. Put the server behind your TLS proxy, or set `SERVER_NAME` to your domain so Caddy obtains a certificate.

Uploaded files are stored under the demo's private `var/` directory; never expose it from the web root.

## Services

| Service | Image | Notes |
| --- | --- | --- |
| `php` | `dunglas/frankenphp:1-php8.5-alpine` | Symfony 8.1; the bundle mounted from the repository root through a Composer path repository; public DNS servers pinned for Composer |
| `db` | `mysql:8.4` (no host port, REQ-DEMO-006) | Demo credentials on the private Compose network (nothing secret in the repository) |

The OCR programs and the malware scan of the demo are set up by `demo/symfony8/Dockerfile` and the demo's
`config/packages/nowo_document_extract_kit.yaml`.

## PHP version policy

Symfony 8 demos run on the **newest PHP minor published in the official FrankenPHP images** that the demo's
`require.php` allows: today PHP **8.5**. The demo pins its direct Symfony requirements to `8.1.*` like the rest of the family (REQ-DEMO-012; without Flex, components pulled in only indirectly, such as `symfony/http-foundation`, may resolve to the latest patched 8.2.x); CI forward jobs keep testing the bundle on 8.2. When
FrankenPHP ships a newer PHP and the constraint allows it, the image moves in a follow-up change (REQ-DEMO-010).

## Worker and classic mode

`FRANKENPHP_MODE` lives in `.env` (template `.env.example`, default `worker`) and Compose passes it to the container;
it is not baked into the image.

- `worker` (default): `docker/frankenphp/Caddyfile`, `php_server { hot_reload; worker { file /app/public/index.php;
  watch } }`. The kernel boots once and is kept alive between requests, **without a kernel reset**: the setting the
  bundle is built and tested for ([FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md)).
- `classic`: the entrypoint uses `docker/frankenphp/Caddyfile.dev` (plain `php_server { hot_reload }`, one process per
  request).

Switch by editing `.env` and recreating the container (`docker compose up -d`); a plain `restart` does not reload the
environment and no rebuild is needed. `APP_SECRET` is generated into `.env` by the entrypoint on the first start.

## Development tools

| Tool | Package (`require-dev`) | Registered for |
| --- | --- | --- |
| Web Profiler (toolbar, `/_profiler`) | `symfony/web-profiler-bundle` | `dev`, `test` |
| Debug (`dump()` server) | `symfony/debug-bundle` | `dev` |
| Nowo Twig Inspector | `nowo-tech/twig-inspector-bundle` | `dev`, `test` |
| Nowo Hot Reload (`config/packages/dev/nowo_hot_reload.yaml`) | `nowo-tech/hot-reload-bundle` | `dev`, `test` |

`config/packages/dev/twig.yaml` turns the Twig cache off and `docker/php-dev.ini` sets `opcache.revalidate_freq=0`, so
changes show on refresh.

## Bundle registration

```php
// demo/symfony8/config/bundles.php
Nowo\UiKitBundle\NowoUiKitBundle::class                           => ['all' => true],
Nowo\FormKitBundle\NowoFormKitBundle::class                       => ['all' => true],
Nowo\DocumentExtractKitBundle\NowoDocumentExtractKitBundle::class => ['all' => true],
```

The demo's `config/packages/nowo_document_extract_kit.yaml` enables the review pages, keeps the remote engines off and
points the local engines at the programs of the image. The shell is UiKit's demo layout with its default theme (no CSS
framework, no CDN; REQ-DEMO-014); the forms use FormKit (REQ-DEMO-015).

## Makefile targets

`make -C demo/symfony8 help` lists them: `up`, `down`, `restart`, `build`, `ensure-up`, `install`, `setup`,
`db-schema`, `shell`, `logs`, `cache-clear`, `update-bundle`, `update-deps` (REQ-MAKE-008), `test` (container and Twig
lint), `test-coverage` (the same lint: the demo has no PHPUnit suite), `verify` (HTTP 200 on `/`), `release-check`
(`update-bundle`, `test`, `verify`, REQ-DEMO-007), `test-e2e`, `demo-screenshots`.

## Timeouts

Without Messenger, a document is processed in the upload request, and OCR of a scanned PDF can take as long as
`engines.tesseract.timeout` per page. Keep PHP `max_execution_time` above the engines' timeouts, itself below Caddy's
`servers.timeouts.write`, and mind FrankenPHP's `max_wait_time` for queued requests; or enable Messenger so the upload
returns at once and a worker processes the document ([CONFIGURATION.md](CONFIGURATION.md#timeouts)).

## Troubleshooting

- `Demo not ready (HTTP 000)` right after `make up`: the first `composer install` runs inside the container; wait and
  run `make up` again.
- Composer DNS errors on WSL: the Compose file pins public DNS servers for the `php` service.
- Every upload refused with `scan_failed`: the malware scanner the demo is configured with is not reachable; check the
  container logs (`make -C demo/symfony8 logs`).
- A document ends `failed` with `no_engine`: `bin/console nowo:document-extract:engines` shows which engines are
  available (a missing binary makes an engine unavailable).
- Changes not visible in worker mode: `watch` restarts the workers on file changes; if a change is still not picked
  up, switch to `FRANKENPHP_MODE=classic` and recreate the container.
- No toolbar: check `APP_ENV=dev` and `APP_DEBUG=1` in `.env`, then recreate the container.
