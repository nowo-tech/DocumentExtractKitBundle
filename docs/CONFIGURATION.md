# Configuration

## Table of contents

- [Full reference](#full-reference)
- [Runtime settings](#runtime-settings)
  - [Settings table](#settings-table)
  - [Serving settings from the database](#serving-settings-from-the-database)
  - [Per-tenant settings from your own provider](#per-tenant-settings-from-your-own-provider)
- [Integration points](#integration-points)
- [Tenants](#tenants)
- [Intake and storage](#intake-and-storage)
- [Scanner](#scanner)
- [Engines and routing](#engines-and-routing)
  - [CSV mappings](#csv-mappings)
  - [Claude engine](#claude-engine)
  - [Local vision model engine](#local-vision-model-engine)
- [Remote engines and budget](#remote-engines-and-budget)
- [Retention](#retention)
- [Export](#export)
- [Messenger](#messenger)
- [Audit](#audit)
- [Security](#security)
- [UI](#ui)
  - [Overriding templates](#overriding-templates)
- [REST API](#rest-api)
- [Auto-approval](#auto-approval)
- [Three-way match](#three-way-match)
- [HEIC / HEIF conversion](#heic--heif-conversion)
- [Doctrine](#doctrine)
- [Page count, pixel and memory limits](#page-count-pixel-and-memory-limits)
- [Timeouts](#timeouts)
- [Rules checked at build time](#rules-checked-at-build-time)
- [Translations](#translations)

The tree is strict (REQ-SF-006): an unknown key, a value out of range or an invalid combination fails the container
build with a message naming the path. Every key below is optional; the values shown are the defaults.

## Full reference

```yaml
nowo_document_extract_kit:
    tenant:
        default: default                # tenant of single-tenant hosts (and of the console by default)
        resolver: null                  # TenantResolverInterface service id (the tenant of the current request)
        required: null                  # true: refuse work without a tenant; null: on when a resolver is set
    settings_provider: null             # DocumentExtractKitConfigProviderInterface service id (per-tenant settings)
    subject_access: null                # SubjectAccessInterface service id (default: every link allowed, "type #id")
    actor_resolver: null                # ActorResolverInterface service id (default: the signed-in user identifier)
    party_resolver: null                # PartyResolverInterface service id (default: no suggestion)
    doctrine:
        entity_manager: null            # EM whose connection holds the tables (null: the default EM)
        table_prefix: nowo_             # ^[a-z][a-z0-9_]{0,15}$ or ''
        max_replays: 3                  # attempts of a write unit after a lock conflict, 1..10
    intake:
        max_bytes: 20971520             # 20 MiB; runtime setting max_bytes (1 KiB..100 MiB)
        max_pages: 20                   # runtime setting max_pages (1..500)
        max_subjects: 10                # host records linked to one document, 1..50
        reuse_duplicates: false         # same file + same uploader + same records: return the earlier extraction
    storage:
        directory: '%kernel.project_dir%/var/document-extract'   # env-only; outside the web root
        service: null                   # SourceFileStoreInterface service id instead of the directory
        payload_cipher: null            # PayloadCipherInterface service id (extracted data encrypted at rest)
    party_keys:                         # keyed search keys of party tax ids, IBANs, e-mails (data-subject search)
        enabled: false                  # off: no keys stored, party search refused
        secret: null                    # env-only, >= 32 bytes, e.g. '%env(DOCUMENT_EXTRACT_PARTY_KEY_SECRET)%'; required when enabled
                                        # (a literal or previous secret under 32 bytes fails the container build; an env value
                                        # fails when the container first builds the store, never at the first write)
        key_id: k1                      # stored with each key; change it with the secret when rotating
        previous: {}                    # key id => earlier env-only secret, searched (never written) after a rotation
    scanner:
        service: null                   # MalwareScannerInterface service id instead of clamd
        clamd:
            dsn: 'unix:///run/clamav/clamd.ctl'   # env-only; unix:// or tcp://
            connect_timeout: 5.0        # seconds, 0.1..60
            read_timeout: 60            # seconds, 1..600
    retention:
        days: 90                        # source file after the decision or failure; runtime setting retention_days (1..3650)
        pending_days: 180               # unreviewed documents: source + data purged, then failed (review_expired); runtime setting pending_retention_days (1..3650)
        data_days:                      # extracted data after the decision, by final status (0 = kept)
            approved: 0
            rejected: 90
            failed: 90
    routing:
        prefer: local                   # local | remote: after the parsers, local OCR first or a remote engine first
        accept_confidence: 0.85         # the cascade stops at the first result without errors at or above this, 0..1
        max_attempts: 3                 # pipeline attempts before a transient failure becomes failed, 1..10
        retry_delay: 300                # seconds before a transient failure is retried, 1..86400
        processing_lease: 1800          # seconds a claimed document belongs to its worker, 60..86400 (checked)
    export:
        csv_delimiter: ','              # ',' | ';' | '|' | 'tab'
        csv_decimal: '.'                # '.' | ','
        csv_bom: false                  # UTF-8 byte-order mark (spreadsheet programs)
        max_documents: 10000            # extractions in one export, 1..1000000
        include_address: false          # utility bill supply address in CSV exports (personal data, Q-DX2-12)
    messenger:
        enabled: false                  # process through Messenger (else in the uploading request)
        bus: messenger.default_bus
        transport: null                 # transport name (null: your messenger routing)
    audit:
        auditkit: true                  # AuditKit action log when its recorder exists
        sink: null                      # DocumentExtractAuditSinkInterface service id instead
        log_level: notice               # debug | info | notice | warning
    engines:
        work_dir: null                  # private work directory (null: a fresh 0700 directory per call in the system temp)
        memory_limit: 1073741824        # address-space cap of every external program, bytes (0: none; else >= 64 MiB)
        prlimit: /usr/bin/prlimit       # env-only; applies memory_limit and the PDF copy size cap when executable (util-linux)
        disabled: []                    # engine names switched off, e.g. [tesseract]
        pdf_info:
            binary: /usr/bin/pdfinfo    # env-only; counts PDF pages at intake (PDFs are refused without it)
            timeout: 10.0               # seconds, 1..600
            idle_timeout: 10.0          # seconds, 1..600
        pdf_pages:                      # cuts a PDF to the counted pages before any remote call (no PDF goes remote without them)
            pdfseparate: /usr/bin/pdfseparate   # env-only (poppler-utils)
            pdfunite: /usr/bin/pdfunite         # env-only (poppler-utils)
            timeout: 30.0               # seconds for all the pages together, and again for the join, 1..600
            idle_timeout: 30.0          # seconds, 1..600
            max_bytes: null             # largest copy, bytes (null: intake.max_bytes; the smaller of both applies)
        pdf_text:
            binary: /usr/bin/pdftotext  # env-only
            timeout: 30.0               # seconds, 1..600
            idle_timeout: 15.0          # seconds, 1..600
        tesseract:
            binary: /usr/bin/tesseract  # env-only
            pdftoppm: /usr/bin/pdftoppm # env-only
            languages: spa+eng          # up to six tesseract language codes joined by "+"
            timeout: 60.0               # seconds per page, 1..600
            idle_timeout: 30.0          # seconds, 1..600
            max_pages: 10               # pages OCR'd per document, 1..100
            dpi: 300                    # highest render resolution of PDF pages, 72..600 (lowered to fit max_megapixels)
            max_megapixels: 40          # largest image or rendered page OCR reads, 1..200 (millions of pixels)
        csv:
            mappings: {}                # bank CSV exports by name (see below)
        anthropic:
            enabled: false              # register the Claude engine (needs anthropic-ai/sdk)
            api_key: null               # secret; '%env(ANTHROPIC_API_KEY)%' or runtime setting anthropic_api_key
            model: claude-haiku-5-5     # runtime setting anthropic_model
            base_url: 'https://api.anthropic.com'   # env-only, https; %env(…)% is checked on every call
            max_tokens: 16000           # 1024..64000
            timeout: 120.0              # total seconds of one API request, 5..600
            connect_timeout: 10.0       # no effect since 0.2.2, accepted for compatibility, 1..60 (see Timeouts)
            region: null                # data region stated to administrators (per your provider agreement)
            retention: null             # data retention stated to administrators
        openai_compatible:              # local vision model behind an OpenAI-compatible endpoint (kind remote)
            enabled: false              # needs symfony/http-client and nowo-tech/outbound-url-guard-bundle
            base_url: null              # env-only (%env(…)% is checked on every call), required when enabled; the bundle calls {base_url}/chat/completions
            allow_private: false        # env-only: private and loopback addresses (cloud metadata always refused)
            allow_http: false           # env-only: plain http, only together with allow_private
            api_key: null               # secret; '%env(…)%' or runtime setting openai_compatible_api_key, never a literal
            model: null                 # runtime setting openai_compatible_model; required
            structured_output: json_schema   # json_schema (strict schema) | json_object (schema in the instructions)
            count_in_budget: true       # false: free local model, the budget guard is skipped (meteredByHost)
            max_pages: 10               # PDF pages rendered and sent, 1..50; longer PDFs are not sent to this engine
            max_tokens: 8000            # 256..64000
            timeout: 180.0              # total seconds of one request, 5..600
            max_response_bytes: 4194304 # largest answer read, 65536..33554432
            region: null                # where the endpoint runs, stated to administrators
            retention: null             # what the endpoint keeps, stated to administrators
        norma43:
            split_accounts: true        # one extraction per account of a file; false: first account + warning ACCOUNTS_IGNORED
            max_accounts: 20            # 1..200; a file with more accounts fails with too_many_accounts
        heic:                           # 0.2.0: HEIC / HEIF to PNG before OCR (see below)
            enabled: false              # take HEIC / HEIF in; off: refused with converter
            heif_info: /usr/bin/heif-info       # env-only (libheif); reads the image size, decodes nothing
            heif_convert: /usr/bin/heif-convert # env-only (libheif); decodes the primary image to PNG
            converter: null             # ImageConverterInterface service id instead of the libheif programs
            timeout: 30.0               # wall-clock seconds of each program, 1..600
            cpu_seconds: 30             # CPU seconds of each program (prlimit), 1..600
            memory_limit: 1073741824    # address space of each program (prlimit), 64 MiB..8 GiB
            max_bytes: 52428800         # largest HEIC / HEIF file converted, 1 KiB..100 MiB
            min_libheif: 1.22.0         # lowest libheif allowed (see below); null: no minimum, at the host's own risk
    auto_approval:                      # 0.2.0: fenced automatic approval, off by default (see below)
        enabled: false                  # switch (configuration only, never the database); accepts %env(bool:…)%
        tenants: []                     # tenants that opted in (default tenant policy)
        document_types: []              # types that may be approved automatically (empty: none)
        engines: [norma43, camt053, ofx, csv_mapping]   # engines whose results may be approved automatically (others: build warning)
        min_confidence: 0.98            # lowest read confidence, 0.90..1 (AutoApprovalSettingsInterface per tenant)
        max_total: null                 # largest amount approved automatically, a decimal string such as "5000.00"
        actor: system:auto-approval     # reviewer id stored on automatic decisions
        reopen_hours: 72                # hours an automatic approval may be reopened, 0..720 (0: never)
    three_way_match:                    # 0.2.1: invoice / purchase order / delivery note proposals, off by default (see below)
        enabled: false                  # switch
        price_tolerance: '0.01'         # unit price difference that is not a price_mismatch (decimal string)
        quantity_tolerance: '0'         # quantity difference that is not a quantity_mismatch (decimal string)
        max_group: 20                   # most documents of one purchase order compared, 2..50 (oldest first)
        max_lines: 200                  # most lines of a document compared line by line, 1..500 (above: too_many_lines)
        key_secret: null                # env-only HMAC secret of the order keys, >= 32 bytes; required when enabled
    remote:
        enabled: false                  # env-only global kill switch of every remote engine; accepts %env(bool:…)%
        tenants: []                     # tenants that opted in (default tenant policy)
        tenant_policy: null             # TenantPolicyInterface service id instead of the list
        budget_guard: null              # ExtractionBudgetGuardInterface service id instead of the daily caps
        daily_calls: 0                  # remote calls per tenant and UTC day; runtime setting remote_daily_calls
        daily_pages: 0                  # pages per tenant and UTC day; runtime setting remote_daily_pages
        max_pages: 20                   # most pages of a document sent to a remote engine, 1..100
    security:
        access_roles: [ROLE_ADMIN]      # roles that may use the pages (view, upload)
        review_roles: [ROLE_ADMIN]      # roles that may also review, approve, link, erase and export
        access_checker: null            # AccessCheckerInterface service id, or allow_all (demos only)
        allow_unauthenticated: false    # let anonymous visitors in (demos only)
    ui:
        enabled: false                  # register the review pages
        path_prefix: /document-extract
        layout: null                    # base layout (null: nowo_ui_kit.layouts.admin)
        per_page: 25                    # 5..200
        breadcrumbs: true
    api:                                # 0.2.0, see API.md
        enabled: false                  # register the REST API (import type nowo_document_extract_kit_api)
        path_prefix: /api               # host API prefix; routes at <path_prefix>/document-extract/v1
        require_authorization_header: true   # 401 without an Authorization header (cross-site forms)
        allowed_auth_schemes: [Bearer]       # Authorization schemes accepted; any other answers 401 (never Basic/Digest/Negotiate)
        rate_limiter: null              # RateLimiterFactory service id (symfony/rate-limiter); key tenant + actor
        per_page: 50                    # list page size and largest limit, 1..200
    runtime:                            # where each runtime setting comes from (see below)
        max_bytes: { source: env, key: document_extract.max_bytes, on_error: fail_closed }
        # … one entry per runtime setting
```

Print the processed tree of your application with `bin/console config:dump-reference nowo_document_extract_kit` and
the effective values with `bin/console nowo:document-extract:settings [--tenant=…]`.

## Runtime settings

The bundle reads its tenant-facing settings through `DocumentExtractKitConfigProviderInterface` on every use (never
cached across requests) and clamps every answer to its range: a provider is never trusted (REQ-RUNTIME-004). Env-only
settings (the remote kill switch, binary paths, the storage directory, the clamd DSN, the API base URL) are fixed in the
configuration and never read from the database.

### Settings table

The same catalogue is available in PHP as `Nowo\DocumentExtractKitBundle\Application\SettingsCatalog::settings()`, for
a settings screen or to pre-fill the settings.

| Setting | Type | Default | Secret | Env-only | Configuration path | Runtime source |
| --- | --- | --- | --- | --- | --- | --- |
| `remote_daily_calls` | int (0..100000) | `0` | no | no | `remote.daily_calls` | `runtime.remote_daily_calls` |
| `remote_daily_pages` | int (0..1000000) | `0` | no | no | `remote.daily_pages` | `runtime.remote_daily_pages` |
| `max_pages` | int (1..500) | `20` | no | no | `intake.max_pages` | `runtime.max_pages` |
| `max_bytes` | int (1024..104857600) | `20971520` | no | no | `intake.max_bytes` | `runtime.max_bytes` |
| `retention_days` | int (1..3650) | `90` | no | no | `retention.days` | `runtime.retention_days` |
| `pending_retention_days` | int (1..3650) | `180` | no | no | `retention.pending_days` | `runtime.pending_retention_days` |
| `accept_confidence` | float (0..1) | `0.85` | no | no | `routing.accept_confidence` | `settings_provider` only |
| `csv_delimiter` | string | `,` | no | no | `export.csv_delimiter` | `settings_provider` only |
| `csv_decimal` | string | `.` | no | no | `export.csv_decimal` | `settings_provider` only |
| `data_retention_days` | int (0..36500) | `0` (approved), `90` (rejected, failed) | no | no | `retention.data_days` | `settings_provider` only |
| `anthropic_model` | string | `claude-haiku-5-5` | no | no | `engines.anthropic.model` | `runtime.anthropic_model` |
| `anthropic_api_key` | string | (none) | **yes** | no | `engines.anthropic.api_key` | `runtime.anthropic_api_key` |
| `openai_compatible_model` | string | (none) | no | no | `engines.openai_compatible.model` | `runtime.openai_compatible_model` |
| `openai_compatible_api_key` | string | (none) | **yes** | no | `engines.openai_compatible.api_key` | `runtime.openai_compatible_api_key` |
| `remote_enabled` | bool | `false` | no | **yes** | `remote.enabled` | — |
| `anthropic_base_url` | string | `https://api.anthropic.com` | no | **yes** | `engines.anthropic.base_url` | — |
| `openai_compatible_base_url` | string | (none) | no | **yes** | `engines.openai_compatible.base_url` | — |
| `openai_compatible_allow_private` | bool | `false` | no | **yes** | `engines.openai_compatible.allow_private` | — |
| `openai_compatible_allow_http` | bool | `false` | no | **yes** | `engines.openai_compatible.allow_http` | — |
| `storage_directory` | string | `%kernel.project_dir%/var/document-extract` | no | **yes** | `storage.directory` | — |
| `scanner_dsn` | string | `unix:///run/clamav/clamd.ctl` | no | **yes** | `scanner.clamd.dsn` | — |
| `pdftotext_binary` | string | `/usr/bin/pdftotext` | no | **yes** | `engines.pdf_text.binary` | — |
| `tesseract_binary` | string | `/usr/bin/tesseract` | no | **yes** | `engines.tesseract.binary` | — |

The local vision model settings (`openai_compatible_model`, `openai_compatible_api_key`) have their own port,
`OpenAiCompatibleSettingsInterface`: a `settings_provider` that also implements it answers them per tenant; otherwise
they come from the bundle configuration or the runtime settings, so an existing provider keeps working unchanged. A
model id is 1 to 128 characters `[A-Za-z0-9._:/@+-]` (anything else: the engine is unavailable); a key is one line of
at most 512 bytes. When that source throws, the engine is unavailable for the call.

When a provider throws, the remote caps fail closed (0 calls, 0 pages) and the other integer settings fall back to
the documented default of the table (so retention never shrinks by accident).

### Serving settings from the database

These settings may be served from the database through `nowo-tech/runtime-setting-contract` (backed by
`nowo-tech/runtime-env-bundle` or `nowo-tech/instance-settings-bundle`, secrets encrypted there). Each has a `runtime`
entry:

```yaml
nowo_document_extract_kit:
    engines:
        anthropic:
            api_key: '%env(default::ANTHROPIC_API_KEY)%'    # fallback when the database has no value
    runtime:
        anthropic_api_key:
            source: db_then_env          # env (default) | db | db_then_env
            key: document_extract.anthropic_api_key
            on_error: fail_closed        # fail_closed (default) | fallback
        remote_daily_calls:
            source: db_then_env
```

| Runtime entry | Default key |
| --- | --- |
| `remote_daily_calls` | `document_extract.remote_daily_calls` |
| `remote_daily_pages` | `document_extract.remote_daily_pages` |
| `max_pages` | `document_extract.max_pages` |
| `max_bytes` | `document_extract.max_bytes` |
| `retention_days` | `document_extract.retention_days` |
| `pending_retention_days` | `document_extract.pending_retention_days` |
| `anthropic_model` | `document_extract.anthropic_model` |
| `anthropic_api_key` | `document_extract.anthropic_api_key` (secret, at most 512 bytes) |
| `openai_compatible_model` | `document_extract.openai_compatible_model` (at most 128 bytes) |
| `openai_compatible_api_key` | `document_extract.openai_compatible_api_key` (secret, at most 512 bytes) |

These values are **instance-wide**: the same value for every tenant. A `source` other than `env` without the runtime
setting resolver registered fails the build. For per-tenant values, use a settings provider.

### Per-tenant settings from your own provider

`settings_provider` names a `DocumentExtractKitConfigProviderInterface`; it wins over the runtime sources and answers
every setting of the table above except the env-only ones, with the `TenantId` as argument. See
[USAGE.md](USAGE.md#per-tenant-settings).

## Integration points

Every port has a default; replace it by naming your service in the configuration (or, for tagged extension points,
by implementing the interface: autoconfiguration adds the tag). Ports live in `Nowo\DocumentExtractKitBundle\Domain\Port`.

| Port | Default | Replace with | What it decides |
| --- | --- | --- | --- |
| `TenantResolverInterface` | `tenant.default` for every request | `tenant.resolver` | The tenant of a web request (null: the pages answer 404) |
| `ActorResolverInterface` | Signed-in user identifier | `actor_resolver` | Who is acting in a web request |
| `DocumentExtractKitConfigProviderInterface` | This configuration, or the runtime settings | `settings_provider` | Per-tenant limits, caps, retention, CSV dialect, model, API key |
| `AccessCheckerInterface` | Roles (`security.access_roles` / `review_roles`) | `security.access_checker` | Whether an actor may view, upload, review, approve, link, erase or export (per document) |
| `SubjectAccessInterface` | Every link allowed, label `type #id` | `subject_access` | Who may link a document to a host record; the record's label at view time (null hides it) |
| `PartyResolverInterface` | No suggestion | `party_resolver` | Host records matching a document party (≤ 5 per party) |
| `SourceFileStoreInterface` | Private directory `storage.directory` | `storage.service` | Where source files live (object storage…) |
| `MalwareScannerInterface` | clamd (`scanner.clamd`) | `scanner.service` | The verdict on every upload |
| `PayloadCipherInterface` | None (clear JSON) | `storage.payload_cipher` | Encryption at rest of the extracted data |
| `TenantPolicyInterface` | `remote.tenants` list | `remote.tenant_policy` | Which tenants opted in to which remote engine |
| `ExtractionBudgetGuardInterface` | Daily calls / pages per tenant (DBAL) | `remote.budget_guard` | Whether a metered remote call may go ahead |
| `DocumentExtractAuditSinkInterface` | PSR-3 log, or the AuditKit action log | `audit.sink` | Where audit entries go |
| `ExtractionQueueInterface` | Synchronous, or Messenger with `messenger.enabled` | `messenger.*` | How a stored document reaches the pipeline |
| `DocumentExtractorInterface` (tag `nowo_document_extract_kit.extractor`) | Built-in engines | Add your own (autoconfigured) | Extra engines in the cascade |
| `DocumentTypeInterface` (tag `nowo_document_extract_kit.document_type`) | `receipt`, `invoice`, `bank_statement`, `transfer_receipt`, `card_statement`, `utility_bill` | Add your own (autoconfigured) | Extra document types |
| `ExportFormatterInterface` (tag `nowo_document_extract_kit.export_formatter`) | `json`, `csv` | Add your own (autoconfigured) | Extra export formats |

Read-only services for your code: `ExtractionReaderInterface` (approved documents), `IntakeService`,
`ReviewService`, `ExportService`, `PersonalData`, `ExtractionPipeline`, `Maintenance` (all public).

## Tenants

The tenant is an opaque string (1–128 printable ASCII bytes, compared exactly). Single-tenant applications keep
`tenant.default`. A multi-tenant host sets `tenant.resolver`: a web request for which the resolver answers null gets
404. `tenant.required` then defaults to true and the console commands need `--tenant` instead of falling back to
`tenant.default`; set `tenant.required: false` explicitly to keep the console fallback with a resolver.
`tenant.required: true` without `tenant.resolver` fails the container build (web requests would otherwise fall back to
`tenant.default`).

## Intake and storage

`intake.max_bytes` and `intake.max_pages` are scalar keys so they accept `%env(int:…)%`; the bundle clamps them at
runtime. `max_subjects` caps the host records linked to one document. Source files are stored in
`storage.directory` (created with private permissions; keep it outside the web root) unless `storage.service` names
your store. `storage.payload_cipher` turns on encryption at rest of the payload, issues, field confidence and party
candidates; with a cipher the `line` and `movement` query tables are not written.

## Scanner

The scan is mandatory. `scanner.clamd.dsn` accepts `unix:///path/clamd.ctl`, `tcp://host:3310` or an `%env()%`
placeholder, whose value is checked on every scan. A scanner error (daemon down, timeout, a DSN that is not allowed)
refuses the upload with `scan_failed`.

## Engines and routing

Cascade order: the parsers (`norma43`, `camt053`, `ofx`, `csv_mapping`, then `pdf_text`), then local OCR
(`tesseract`) and remote engines (`openai_compatible`, `anthropic`, host engines of kind `remote`) in the order of `routing.prefer`: with
`local` (default) the free OCR runs first and a remote engine only when nothing reached `accept_confidence`; with
`remote` the remote engine runs before OCR. Within a kind, the tag priority decides (built-ins: parsers 100..97,
`pdf_text` 50, `openai_compatible` 25, `anthropic` 20, `tesseract` 10). `engines.disabled` removes engines by name. `nowo:document-extract:engines`
prints the cascade.

### CSV mappings

Bank CSV exports differ per bank, so each needs a mapping. A file is recognised by its header line:

```yaml
nowo_document_extract_kit:
    engines:
        csv:
            mappings:
                my_bank:
                    header: 'Date;Value date;Concept;Amount;Balance'   # required: the first line of the file
                    delimiter: ';'
                    decimal: ','
                    thousands: '.'
                    date_format: 'd/m/Y'
                    currency: EUR
                    iban: null
                    columns: { date: 0, value_date: 1, description: 2, amount: 3, balance: 4 }
```

Columns are 0-based; allowed fields are `date`, `value_date`, `description`, `reference`, `amount`, `debit`, `credit`
and `balance`. `date` is required, with `amount` or both `debit` and `credit`.

### Claude engine

```yaml
nowo_document_extract_kit:
    engines:
        anthropic:
            enabled: true
            api_key: '%env(ANTHROPIC_API_KEY)%'
            region: us          # what you state to administrators, per your agreement with the provider
            retention: none
    remote:
        enabled: '%env(bool:DOCUMENT_EXTRACT_REMOTE_ENABLED)%'
        tenants: [default]
        daily_calls: 200
        daily_pages: 1000
```

It needs `anthropic-ai/sdk` ^1.21, `symfony/http-client` and a PSR-17 factory (`nyholm/psr7`). It reads PDFs and
images, sends the document with the type's instructions and JSON schema as structured output, and checks the stop
reason before reading the content (`refusal`, `max_tokens` and other stops fail the call with a static reason). Never
commit the key: use an environment variable, your secrets vault or the encrypted runtime setting.

### Local vision model engine

A vision model you run yourself, behind an OpenAI-compatible endpoint (`POST {base_url}/chat/completions`):

```yaml
nowo_document_extract_kit:
    engines:
        openai_compatible:
            enabled: true
            base_url: '%env(DOCUMENT_EXTRACT_LOCAL_MODEL_URL)%'      # for example http://10.0.0.20:8000/v1
            allow_private: '%env(bool:DOCUMENT_EXTRACT_LOCAL_MODEL_PRIVATE)%'
            allow_http: '%env(bool:DOCUMENT_EXTRACT_LOCAL_MODEL_HTTP)%'
            api_key: '%env(default::DOCUMENT_EXTRACT_LOCAL_MODEL_KEY)%'  # optional
            model: '%env(DOCUMENT_EXTRACT_LOCAL_MODEL)%'
            count_in_budget: false      # a free model on your own hardware
            region: on-premises
            retention: none
    remote:
        enabled: '%env(bool:DOCUMENT_EXTRACT_REMOTE_ENABLED)%'
        tenants: [default]
```

It needs `symfony/http-client` and `nowo-tech/outbound-url-guard-bundle` ^1.6 (the bundle builds its own guard
instance; registering the guard bundle is not required). The engine is of kind **remote**: the document leaves the
PHP host and the bundle cannot prove the endpoint is yours, so the kill switch, the tenant opt-in and the page cap
always apply, and the budget guard too unless `count_in_budget: false` (the engine then reports `meteredByHost()`, so
its usage events are flagged and nothing is counted).

- **Input**: JPEG, PNG and WebP images are sent as `data:` URLs after a header-only pixel check
  (`engines.tesseract.max_megapixels`); PDFs are rendered to PNG page by page with `pdftoppm` under the OCR limits
  (`engines.tesseract.pdftoppm`, `dpi`, `max_megapixels`, `timeout`). A PDF longer than `max_pages` is not sent to
  this engine (no page is dropped silently); GIF and TIFF are not supported by it. No PDF is sent as a file.
- **Request**: a fixed system prompt (the document is untrusted data), the document type's instructions and its JSON
  schema as `response_format` (`json_schema` with `strict: true`; `json_object` puts the schema in the instructions for
  servers without schema-constrained decoding), `temperature: 0`, no tools.
- **Answer**: `finish_reason` must be `stop`; the content must be exactly one JSON object of the schema's shape
  (unknown keys, missing keys or wrong types refuse the whole answer), then the type normalises and validates it as
  for every engine and a person reviews it. The recorded model is the configured one, never the endpoint's claim.
- **Network**: `base_url` is env-only and must be https; plain http needs both `allow_http` and `allow_private`
  and is sent only when the checked address is private or loopback and not a metadata address (servers on your own
  network; IPv4-mapped, NAT64 and 6to4 forms count as their IPv4; a public host over http fails with `unsafe_url`
  even with both switches on). Every call is checked by a dedicated outbound URL guard: private and loopback
  addresses only with `allow_private`, cloud metadata never; the checked address is pinned for the connection, no
  redirect is followed, environment proxies are ignored, the whole call is bounded by `timeout` and the answer by
  `max_response_bytes`. There is no separate connect timeout (see [Timeouts](#timeouts)),
  and the idle timeout cannot be short because a local model may think for minutes before its first byte. An
  unreachable endpoint that drops packets therefore holds the worker for up to `timeout` per attempt (within the
  message lease); point `base_url` at an address that answers or refuses quickly.
- **Key**: optional, sent as a bearer token to the configured base URL only. Give it as an `%env(…)%` placeholder or
  the encrypted runtime setting `openai_compatible_api_key`: a literal key in the configuration fails the build, so it
  never shows in config dumps.

## Remote engines and budget

A remote engine runs only when **all** hold: `remote.enabled` is true (env-only kill switch), the tenant opted in
(`remote.tenants` or your `remote.tenant_policy`), the document has at most `remote.max_pages` pages, and the budget
guard grants the call (engines whose `meteredByHost()` is true skip the guard). The default guard allows
`daily_calls` calls and `daily_pages` pages per tenant and UTC day (both default 0: nothing is sent until you set
them). A denial defers the document (`deferred`, reason `budget`) until `retryAfter` (the next UTC midnight for the
default guard); `nowo:document-extract:maintain` re-queues it then.

## Retention

`retention.days` sets when the source file is purged after the review decision or the failure; `retention.data_days`
when the extracted data is purged, by final status (`0` keeps it). Dates are fixed at decision time: a later change of
the setting does not move documents already decided. The purge runs in `nowo:document-extract:maintain`; a tombstone
row (ids, type, status, dates) stays for the audit trail.

## Export

`export.csv_delimiter`, `csv_decimal` and `csv_bom` set the CSV dialect (per tenant through a settings provider, except
the BOM); the delimiter and the decimal separator must differ. `max_documents` caps one export.

## Messenger

```yaml
nowo_document_extract_kit:
    messenger:
        enabled: true
        transport: async_documents   # or null and route the message yourself

framework:
    messenger:
        transports:
            async_documents: '%env(MESSENGER_TRANSPORT_DSN)%'
        routing:
            Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessExtraction: async_documents
```

The message carries the extraction id only. Transient failures are retried by the bundle with a `DelayStamp` of
`routing.retry_delay` seconds (your transport must support delays), up to `routing.max_attempts`.

`ProcessExtractionHandler` is declared with `#[AsMessageHandler]` and the bundle defines the service and its
`messenger.message_handler` tag itself, only when `messenger.enabled` is on (REQ-SF-003): without the option no handler
is registered and no Messenger class is loaded, so hosts without `symfony/messenger` are unaffected. Retry strategy,
failure transport and the interplay with the processing lease are in [USAGE.md](USAGE.md#messenger-retries-failure-transport-and-idempotency).

## Audit

Entries (action, outcome, tenant, actor, document id, reason code, counts) go to the `document_extract` log channel at
`audit.log_level`, or to the AuditKit action log when `nowo-tech/audit-kit-bundle` is installed and `audit.auditkit` is
true, or to your `audit.sink`. Entries never carry document content.

## Security

The default access checker needs one of `access_roles` for every action and also one of `review_roles` for review,
approve, link, erase and export; it does not distinguish tenants. A multi-tenant host aliases `access_checker` to its
own. `allow_all` with `allow_unauthenticated: true` opens everything (demos only; the pair is enforced). Also protect
`ui.path_prefix` with `access_control`.

## UI

`ui.enabled: true` registers the review pages and needs Twig, `symfony/form`, `symfony/validator`,
`symfony/security-csrf`, UiKit, FormKit and SecurityBundle (unless `allow_unauthenticated`). The pages extend
`ui.layout` (default `nowo_ui_kit.layouts.admin`). The forms use the FormKit profile `document_extract_kit`, declared by
the bundle when the host does not declare it.

### Overriding templates

The templates are registered under the `@NowoDocumentExtractKitBundle` Twig namespace and a file of the application always
wins. To override one, create the same relative path under `templates/bundles/NowoDocumentExtractKitBundle/` (REQ-TWIG-001):

| Subpath | Page |
| --- | --- |
| `index.html.twig` | List of extractions (filters, rows, pager) |
| `upload.html.twig` | Upload form |
| `show.html.twig` | Review page (fields, issues, source preview, actions) |
| `row.html.twig` | Form page to add, edit or remove one row of a list |
| `message.html.twig` | Notice page shown after an action |
| `_upload_fragment.html.twig` | Dialog body of the upload form (form, root errors, actions row), answered instead of `upload.html.twig` when the request carries `X-Nowo-Dialog: 1` |
| `_row_fragment.html.twig` | Dialog body of the row form (form, root errors, actions row), answered instead of `row.html.twig` when the request carries `X-Nowo-Dialog: 1` |
| `_row_summary.html.twig` | Values of the row to remove; included by `row.html.twig` and `_row_fragment.html.twig` |

The three subpaths that start with `_` are partials. The other five are pages that extend a UiKit page template, so a
surgical override can extend the vendor template (`{% extends '@!NowoDocumentExtractKitBundle/show.html.twig' %}`) and
replace one block (`nowo_ui_list_filters`, `nowo_ui_list_row`, `nowo_ui_list_after`, `nowo_ui_show_after`,
`nowo_ui_form_body`) instead of copying the file. The two dialog bodies extend the UiKit fragment layout and have one
block, `body`; `_row_summary.html.twig` has no block, so copy the whole file to change it.

Freeze versus update: a file in `templates/bundles/NowoDocumentExtractKitBundle/` hides the vendor file at that path
until you delete or merge it, so it does not pick up the bundle's fixes on `composer update`. Prefer `ui.layout`, the
UiKit blocks and a block-level override; a full-file copy is an escape hatch. Renaming or removing a subpath or a
documented block is a breaking change and is listed in [UPGRADING.md](UPGRADING.md). To recover upstream, delete the
override, clear the Twig cache and diff against the file under `vendor/nowo-tech/document-extract-kit-bundle/`.

## REST API

`api.enabled: true` registers the API under `api.path_prefix` + `/document-extract/v1` (import the routes with
`type: nowo_document_extract_kit_api`) and needs SecurityBundle (unless `allow_unauthenticated`). It uses the same
access checker, tenant resolver, subject access, intake limits and audit as the pages; the full path is the container
parameter `nowo_document_extract_kit.api_prefix` for `security.yaml`. Keep `require_authorization_header` on: it is
what stops a cross-site form from riding a session cookie. It assumes Bearer-style credentials: keep
`allowed_auth_schemes` to token schemes (default `[Bearer]`), because browsers attach Basic, Digest and Negotiate
credentials to cross-site forms on their own. `rate_limiter` names a host `RateLimiterFactory` (for
example `limiter.document_extract_api` from `framework.rate_limiter`); each request consumes one token of the key
tenant + actor, a refusal answers 429 with `Retry-After` and is audited. Reference and examples:
[API.md](API.md).

## Auto-approval

Off on three levels (Q-DX2-7): `auto_approval.enabled`, the tenant (`auto_approval.tenants`, or
`autoApproval(TenantId, string $type): bool` of a host `remote.tenant_policy` that extends `AbstractTenantPolicy`) and
the type (`auto_approval.document_types`). A document that reaches `pending_review` is approved without a person only
when, in addition:

- the engine that read it is in `auto_approval.engines` (the bank-file parsers by default);
- it has no issue of any severity, including the warning `CARD_NUMBER_MASKED`;
- it is not a duplicate, no party matched more than one host record, and every part of a split file is clean and
  none of them is a duplicate (a re-uploaded file refuses every part, `split_duplicate`);
- with `max_total`, neither `total`, `amount` nor the sum of the absolute movement amounts is above it;
- its read confidence reaches `min_confidence`. The read confidence is the mean confidence of the fields that hold a
  value **and of the type's material fields, an empty material field counting as 0** (0.2.1, owner decision B). The
  material fields are the amounts, dates, IBAN and counterparty of each built-in type
  (`AbstractDocumentType::autoApprovalFields()`; for example the account IBAN, currency, opening and closing balance
  and every movement date and amount of a bank statement), so a sparse OCR or model reading cannot score higher than
  a complete one. Optional fields left empty still do not count;
- none of the type's material fields is empty, whatever the read confidence (0.2.1, refusal `material_missing`): every
  scalar material field holds a value and every row of a list each material field of its rows (a list with no rows is
  left to the type's validation).

  Match issues of the [three-way match](#three-way-match) are not part of these conditions: a `price_mismatch` or a
  `quantity_mismatch` does not stop an automatic approval. Keep invoices out of `auto_approval.document_types` if it
  must. The document confidence shown on the pages counts
  every empty field as 0: a complete bank file without optional data stays near 0.6 there, while its read confidence
  is 1.0. Host types name no material field unless they override `autoApprovalFields()`, so the container build logs
  a warning (in the container compiler log) when `auto_approval.engines` lists an engine that is not a bank-file
  parser **and** `auto_approval.document_types` lists a host type.

A `settings_provider` that implements `AutoApprovalSettingsInterface` answers `autoApprovalMinConfidence(TenantId)`
per tenant (clamped to 0.90..1; a failure turns auto-approval off for the document). The approval is written in the
same write unit as the `pending_review` result, audited as `approve` / `automatic` with the engine and both
confidences, and announced with `DocumentApproved::$automatic`; the audit entry and the event follow the commit, so
a crash in between loses them (see [CONCURRENCY.md](CONCURRENCY.md#events-at-least-once)). Within `reopen_hours` a reviewer with `approve`
access may reopen it (page button, `POST /documents/{id}/reopen`): it goes back to `pending_review` and
`DocumentReopened` is dispatched.

## Three-way match

Off unless `three_way_match.enabled` (S8, 0.2.1). Invoices (`order_number`), purchase orders (`number`) and delivery
notes (`order_number`) pending review or approved are grouped per tenant by their purchase order number, stored as an
HMAC-SHA256 key under `key_secret`, never the number. The number is normalised to Unicode NFC (a composed and a
decomposed `Ä` are the same), its Unicode digits become ASCII digits (`ＰＯ-１２` is `PO12`), it is put in full upper
case (`ß` becomes `SS`, the dotless `ı` becomes `I`, so `straße-1` is `STRASSE1`), and only letters and digits of any
script are kept (spacing, punctuation and case ignored). Letters are not transliterated otherwise: `ÄB-12` and
`AB-12` are different orders. A number that holds any `*` gets no key and is not matched (the bundle masks card
numbers as `*` and the last four digits, so a masked number must not group unrelated orders).
Within a group (at most `max_group` documents, oldest first), two documents of different types are proposed to each
other when their suppliers agree (invoice issuer, order and delivery note supplier: the same tax id when both have
one, else the same name). Lines pair by item code, then description, then the rest in order when both lists are as
long. The issues of a proposal are codes and line positions only:

- `not_ordered`: an invoice line not on the order, or a delivery note line on neither;
- `price_mismatch`: an invoice unit price that differs from the order by more than `price_tolerance`, or another
  currency;
- `quantity_mismatch`: more invoiced than ordered or delivered, or more delivered than ordered, beyond
  `quantity_tolerance`;
- `not_delivered`: a line of the invoice or order that no delivery note of the group (whose proposal is not rejected)
  delivered;
- `too_many_lines`: one of the two documents has more than `max_lines` lines, so the pair is not compared line by
  line; such a delivery note counts as nothing delivered for the other pairs.

`key_secret` is required when the match is on (env-only, at least 32 bytes, for example
`%env(DOCUMENT_EXTRACT_ORDER_KEY_SECRET)%`; the container build fails without it, an env value shorter than 32 bytes
fails when the matcher is first built). Changing it splits existing groups until their documents are written again.

Proposals follow every pipeline and review write of a document in the same write unit, and drop out when it is
rejected, fails, is purged or erased, or names another order; a decision survives as long as the pair is still
proposed. A reviewer confirms or rejects a proposal on the review page or through the REST API; the decision is
audited as `match` and approves, changes or links nothing. Only proposals whose other document the viewer may view are
shown or answered. Documents already stored join their group the next time they are written.

## HEIC / HEIF conversion

`engines.heic.enabled: true` takes HEIC / HEIF uploads in and converts each to a private PNG copy before the engines
(Q-DX2-10). The bundle's converter runs `heif-info` (the image size, nothing decoded) then `heif-convert` (the primary
image only), both under `prlimit` (`memory_limit`, `cpu_seconds`, a file size cap) and `timeout`, in a fresh private
directory removed after the call. The file is refused before decoding above `max_bytes`, without a HEIF `ftyp`
brand, or when any image it declares is above `engines.tesseract.max_megapixels` or 32768 pixels a side; the output
must be a PNG within the same caps. Without `prlimit`, either program, or with libheif older than `min_libheif`, the
converter is unavailable and HEIC documents fail with `converter` (there is no in-process fallback). Install
`libheif-examples` (Debian/Ubuntu) or `libheif-tools` (Alpine) and check with `nowo:document-extract:engines --check`.
`min_libheif` defaults to 1.22.0, the first libheif release with the fixes of the latest known decoder flaws
(CVE-2026-32740 heap overflow in grid tiles, the normal layout of phone photos, and CVE-2026-32741 in mask images;
1.21.0 fixed CVE-2025-68431 and CVE-2025-65586). The gate reads the version `heif-convert --version` prints next to
`libheif`. Distributions backport security fixes without changing the upstream version (Ubuntu 24.04 ships 1.17,
Debian 12 ships 1.15): such a host stays at the default and the converter is unavailable, or it sets
`min_libheif: null` (or a lower version) consciously, after checking its distribution's advisories, at its own risk.
The gate covers libheif only, not the HEVC decoder it loads (libde265, for example CVE-2025-29482): keep libde265 at
the latest release of the distribution (1.0.16 or later upstream) too. `prlimit` and the separate process cap memory
and CPU; they are not a sandbox, the decoder runs as the PHP user. `converter` names a host `ImageConverterInterface`
instead.

## Doctrine

`doctrine.entity_manager` selects the connection of the tables (a DDD host may give the bundle its own entity manager
and connection); the tables are mapped read-only with PHP attributes on the entities in `Infrastructure/Doctrine/Entity`.
`max_replays` is the number of attempts of a write unit after a deadlock or lock timeout.

## Page count, pixel and memory limits

- **Page count.** Intake counts the pages of a PDF with `pdfinfo` (poppler-utils, `engines.pdf_info`), after the
  malware scan. Pages inside compressed object streams count like any other; the `/Type /Page` objects visible in the
  raw bytes only act as a lower bound. A PDF whose pages cannot be counted (too slow, a broken or password-protected
  file, or an answer with more than one `Pages:` line: pdfinfo prints the document's Title and other Info strings
  verbatim before the count, so a string with a newline could forge one) is refused with `DOCX_001` reason
  `pdf_unreadable`; when `pdfinfo` is not installed the reason is `pdf_inspector_missing` (logged as an error; check
  with `nowo:document-extract:engines --check`). More pages than allowed is reason `pages`. That count drives
  `intake.max_pages`, `remote.max_pages`, the daily page cap and the remote token estimate.
- **Pixels.** OCR reads an image only when its header (nothing decoded) says at most `tesseract.max_megapixels`
  million pixels. PDF pages are rendered at `tesseract.dpi`, lowered until the largest page (size and MediaBox read by
  `pdfinfo`) fits in `tesseract.max_megapixels`; below 72 dpi the document is refused, and `pdftoppm` is told to render
  at most that many pixels per page whatever the file claims. These refusals are engine failures (`too_large`,
  `unreadable`), never retried.
- **Memory.** With `prlimit` (util-linux) installed, every external program (`pdfinfo`, `pdftotext`, `pdftoppm`,
  `tesseract`) runs under `prlimit --as=<engines.memory_limit>` (default 1 GiB of address space). Without it the limit
  is skipped (every run logs a warning, `nowo:document-extract:engines --check` fails): cap the worker's memory instead (`ulimit -v` in the service script, a container memory limit or a
  systemd `MemoryMax=`).
- **Work directory.** Without `engines.work_dir`, every engine call and every source copy gets a fresh directory with a
  random name and mode 0700 directly in the system temporary directory (which must be sticky or closed to others).
  A configured `work_dir` is created 0700 when missing and refused when it is not owned by the PHP process user or
  gives any right to group or others. Scratch files are created exclusively with mode 0600 before a byte is written.

## Timeouts

`routing.processing_lease` must cover the built-in engines' worst case: `pdf_text.timeout + pdf_info.timeout +
tesseract.timeout × (tesseract.max_pages + 1)` plus, with the Claude engine, `anthropic.timeout` and twice
`pdf_pages.timeout` (the PDF is cut to its counted pages before the call; the SDK does not retry: one budget
reservation is one call; a transient failure is a new pipeline attempt). With the defaults: 30 + 10 + 60 × 11 + 120 +
2 × 30 = 880 s, below the 1800 s default lease. The local vision model engine adds `openai_compatible.timeout`,
`tesseract.timeout` (the page render) and twice `pdf_pages.timeout` (with both remote engines on and the defaults: 1180 s). Your own engines' timeouts are yours to fit
in. Without Messenger, processing runs in the upload request: keep PHP `max_execution_time` (and your server's write
timeout) above the engines' timeouts, or enable Messenger.

Both remote engines have one time limit, `timeout`: it bounds the whole call (connection, generation and answer), and
the endpoint may stay silent for all of it, because a model sends no byte while it generates. Neither has a separate
connect timeout: the HttpClient versions the bundle supports have no common option for it (`max_connect_duration` came
with 8.1, best effort without curl). `anthropic.connect_timeout` is still accepted
and validated (1..60) but **has no effect since 0.2.2**. Until 0.2.1 it was applied as the longest silence allowed, so
a generation longer than it (10 s by default) was cut. An endpoint that drops packets holds the worker for up to
`timeout` per attempt.

A call that is cut counts towards the daily cap: its budget reservation is released only when no connection was made.
If you decorate an engine's HTTP client with a retrying client, one reservation covers several requests.

Install `ext-curl` in production. Without it (and without `amphp/http-client`) HttpClient uses PHP streams, where an
endpoint that sends its response headers very slowly, byte by byte, is not bounded by `timeout`.

## Rules checked at build time

- `security.access_checker: allow_all` needs `security.allow_unauthenticated: true`.
- `routing.processing_lease` covers the engine timeouts (above).
- `doctrine.table_prefix`, `ui.path_prefix`, `scanner.clamd.dsn`, `engines.anthropic.base_url` (https) and
  `engines.tesseract.languages` have fixed formats.
- `engines.anthropic.enabled` needs `anthropic-ai/sdk`, `symfony/http-client` and a PSR-17 implementation.
- `engines.openai_compatible.enabled` needs `symfony/http-client`, `nowo-tech/outbound-url-guard-bundle` and a
  `base_url`; `base_url` is an http(s) URL without user info, query or fragment; a plain http `base_url` needs
  `allow_http`, and `allow_http` needs `allow_private`; `api_key` is null or an `%env(…)%` placeholder.
- `messenger.enabled` needs `symfony/messenger`.
- `ui.enabled` needs its packages and CSRF protection.
- `api.enabled` needs SecurityBundle (unless `security.allow_unauthenticated`); `api.rate_limiter` needs
  `symfony/rate-limiter`; `api.path_prefix` has the format of `ui.path_prefix`.
- A `runtime.*.source` other than `env` needs the runtime setting resolver.
- CSV mappings need `date` and `amount` (or `debit` and `credit`) columns.

## Translations

Domain `NowoDocumentExtractKitBundle`, ten locales (`ca`, `de`, `en`, `es`, `eu`, `fr`, `gl`, `it`, `nl`, `pt`).
Override any key in your application:

```yaml
# translations/NowoDocumentExtractKitBundle.es.yaml
document_extract:
    error:
        intake:
            scan_failed: 'No se ha podido analizar el archivo. Inténtalo más tarde.'
```
