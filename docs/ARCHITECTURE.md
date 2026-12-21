# Architecture

## Table of contents

- [Layers](#layers)
- [Ports](#ports)
- [Layer rules](#layer-rules)
- [Architecture checks](#architecture-checks)
- [Pipeline flow](#pipeline-flow)
  - [Intake](#intake)
  - [Processing](#processing)
  - [Review and afterwards](#review-and-afterwards)
- [Statuses](#statuses)
- [Data model](#data-model)
- [Persistence](#persistence)
- [Host kinds](#host-kinds)

## Layers

```
src/Domain/Model/           value objects: TenantId, ActorId, DocumentId, SubjectRef, Extraction, ExtractionStatus,
                            SourceFile, PartyMatch, ApprovedDocument, ExactText (identifier rules), ListCursor
                            (keyset position of the API list)
src/Domain/Document/        typed documents: Invoice, InvoiceLine, TaxLine, Receipt, BankStatement, Movement, Party,
                            TransferReceipt, CardStatement, CardMovement, UtilityBill
src/Domain/Type/            DocumentTypeInterface, AbstractDocumentType, ReceiptType, InvoiceType, BankStatementType,
                            TransferReceiptType, CardStatementType, UtilityBillType,
                            Schema (JSON schema helpers)
src/Domain/Extraction/      engine SPI values: ExtractionInput, EngineCandidate, EngineUsage, ExtractionResult,
                            AbstractDocumentExtractor (optional base for engines)
src/Domain/Validation/      ValidationReport, Issue, Severity, TaxIdValidator, IbanValidator, BicValidator,
                            CupsValidator
src/Domain/Port/            ports (below) and their value types: BudgetRequest, BudgetDecision, DocumentAction,
                            EngineKind, ExportOptions, ScanVerdict, PdfFacts
src/Domain/Event/           after-commit events (ids, codes and figures only)
src/Domain/Exception/       DocumentExtractKitException and the coded exceptions (DOCX_001..009)
src/Domain/Audit/           AuditEntry
src/Domain/Support/         Decimal (exact amounts), Coerce (untrusted values)
src/Application/            IntakeService, ExtractionPipeline, ReviewService, ExtractionQueries, ExtractionReader,
                            ExportService, Maintenance, PersonalData, EngineRegistry, DocumentTypeRegistry,
                            PartyMatcher, Settings, SettingsCatalog, Auditor, MediaTypes, IntakeRequest,
                            IntakeOutcome, ApiDocumentPresenter (UI-free array shapes of the REST API)
src/Infrastructure/Engine/  Norma43Parser, Camt053Parser, OfxParser, CsvStatementParser (+ CsvMapping),
                            PdfTextEngine (pdftotext), TesseractEngine (pdftoppm + tesseract),
                            PdfInfoInspector (pdfinfo: page count and sizes)
src/Infrastructure/Dbal/    DbalExtractionStore, DbalBudgetGuard, DbalWriteRunner, ConnectionOnlyRegistry,
                            ExtractionRowMapper, TableNames, DbalSql
src/Infrastructure/Doctrine/ read-only entities and SchemaMetadataListener (prefix, collations)
src/Infrastructure/Export/  JsonExportFormatter, CsvExportFormatter
src/Infrastructure/Storage/ FilesystemSourceStore
src/Infrastructure/Scanner/ ClamdScanner
src/Infrastructure/Process/ SymfonyCommandRunner (timed subprocesses)
src/Infrastructure/Config/  ConfiguredConfigProvider
src/Infrastructure/Support/ defaults: SynchronousQueue, ConfiguredTenantPolicy, NullPartyResolver, OpenSubjectAccess,
                            PsrLogAuditSink, UuidV7IdGenerator, TempFiles
src/Infrastructure/Symfony/ Command (console), Controller + Form + Routing (review pages; REST API:
                            DocumentExtractApiController, ApiProblem, ApiOptions), Security (guard, access
                            checkers, actor and tenant resolvers), DependencyInjection (configuration tree, service
                            definitions, compiler passes)
src/Bridge/Http/            RemoteCall, RemoteAnswer: one bounded HTTP call of a remote engine
src/Bridge/Anthropic/       AnthropicExtractor, AnthropicClientFactory, AnthropicTransport (anthropic-ai/sdk)
src/Bridge/OpenAiCompatible/ OpenAiCompatibleExtractor, OpenAiCompatibleClient (symfony/http-client contracts,
                            nowo-tech/outbound-url-guard-bundle)
src/Bridge/Messenger/       ProcessExtraction, ProcessExtractionHandler, MessengerExtractionQueue
src/Bridge/AuditKit/        AuditKitAuditSink
src/Bridge/RuntimeSetting/  RuntimeSettingConfigProvider (nowo-tech/runtime-setting-contract)
```

## Ports

Every port is a plain PHP interface in `Domain\Port` whose signatures use only the bundle's value objects, scalars,
PHP built-ins and PSR types: no Symfony, Doctrine, HTTP or console type (REQ-ARCH-001 rule 3). Every port that depends
on who is asking takes the `TenantId` (and the `ActorId` where it matters).

| Port | Role | Default adapter |
| --- | --- | --- |
| `DocumentExtractorInterface` | An engine of the cascade | Parsers, `PdfTextEngine`, `TesseractEngine`, `AnthropicExtractor`, `OpenAiCompatibleExtractor` |
| `PdfPageRendererInterface` | PDF pages as PNG images for an image-only engine (0.2) | `PopplerPageRenderer` |
| `OpenAiCompatibleSettingsInterface` | Model id and API key of the local vision model engine, per tenant (0.2; optional on a `settings_provider`) | `ConfiguredConfigProvider`, `RuntimeSettingConfigProvider` |
| `ExtractionStoreInterface` | Extractions, subject links, party keys, line / movement rows; optimistic versioning | `DbalExtractionStore` |
| `ExtractionReaderInterface` | Approved documents for consumers | `ExtractionReader` |
| `ExtractionQueueInterface` | Hand a stored document to the pipeline | `SynchronousQueue`, `MessengerExtractionQueue` |
| `SourceFileStoreInterface` | Source files (tenant-bound references, read as a stream) | `FilesystemSourceStore` |
| `ScratchFilesInterface` | Private temporary copies for the engines | `TempFiles` |
| `MalwareScannerInterface` | Verdict on every upload | `ClamdScanner` |
| `PdfInspectorInterface` | Page count and page sizes of a PDF (`PdfFacts`; null: refuse) | `PdfInfoInspector` |
| `ExtractionBudgetGuardInterface` | Reserve / settle / release metered remote calls | `DbalBudgetGuard` |
| `TenantPolicyInterface` | Tenant opt-in of remote engines | `ConfiguredTenantPolicy` |
| `PartyResolverInterface` | Host records for document parties | `NullPartyResolver` |
| `SubjectAccessInterface` | May link a host record; its label at view time | `OpenSubjectAccess` |
| `AccessCheckerInterface` | May the actor do an action (on a document) | `RoleAccessChecker`, `AllowAllAccessChecker` (demos) |
| `ActorResolverInterface` / `TenantResolverInterface` | Actor and tenant of a web request | `SecurityActorResolver` / `DefaultTenantResolver` |
| `DocumentExtractKitConfigProviderInterface` | Per-tenant settings | `ConfiguredConfigProvider`, `RuntimeSettingConfigProvider` |
| `PayloadCipherInterface` | Encryption at rest of the extracted data | none (off) |
| `DocumentExtractAuditSinkInterface` | Audit entries | `PsrLogAuditSink`, `AuditKitAuditSink` |
| `ExportFormatterInterface` | Export formats | `JsonExportFormatter`, `CsvExportFormatter` |
| `IdGeneratorInterface` | Extraction, event and usage ids | `UuidV7IdGenerator` |
| `WriteRunnerInterface` | One transaction per write unit, replayed on lock conflicts | `DbalWriteRunner` |
| `ThreeWayMatchStoreInterface` | Order keys and three-way match proposals, tenant-scoped (0.2.1) | `DbalThreeWayMatchStore` |

Public surface: the ports, the value objects, the typed documents, the document types, the events, the enums, the
exceptions, the Application services and `AbstractDocumentExtractor` (the base meant to be extended, optional).
Concrete services are `final`.

## Layer rules

- **Domain** is plain PHP: no Symfony, Doctrine, HTTP or console type in any port, value object, event or exception
  signature (REQ-ARCH-001 rule 3); it may use PSR interfaces only.
- **Application** depends on Domain (and PSR clock / log / event-dispatcher, transaction-contract's
  `ConcurrencyConflict`); it never names a Symfony or Doctrine type and never uses transaction-doctrine.
- **Infrastructure** adapts the ports: DBAL store, budget guard and write runner, Doctrine mapping, engines over
  external programs, exporters, file store, clamd client.
- **UI** (`Infrastructure\Symfony\{Command, Controller, Form, Routing, Security}`) is the framework edge: console
  commands, the review pages and their forms, the route loader, the guard and the access checkers.
- **Bridge** adapts optional packages (Anthropic SDK, Messenger, AuditKit, runtime-setting-contract) to Domain ports.
- **DependencyInjection** (`Infrastructure\Symfony\DependencyInjection` and the bundle class) is the composition root
  and may see every layer.
- The bundle never calls `persist()`, `flush()`, `clear()` or `resetManager()` on any entity manager.

## Architecture checks

[Deptrac](https://github.com/deptrac/deptrac) checks the dependencies between the layers (REQ-ARCH-002; `deptrac.yaml`,
`composer deptrac`, run in `make release-check` and in the CI PHPStan job). The run is strict: `deptrac analyse
--no-progress --fail-on-uncovered --report-uncovered`, then `deptrac debug:unassigned`. A violation, a dependency on an
unlisted vendor namespace, or a class under `src/` that belongs to no layer fails the build. The expected result is
"Violations 0, Uncovered 0" and "There are no unassigned tokens".

| Deptrac layer | Namespaces | May depend on |
| --- | --- | --- |
| `Domain` | `Domain` | itself, `psr/*` contracts |
| `Application` | `Application` | `Domain`, `psr/*` contracts, `nowo-tech/transaction-contract` |
| `Infrastructure` | `Infrastructure` except the UI edge and DI | `Domain`, `Application`, PSR, transaction-contract, Symfony, Doctrine, transaction-doctrine |
| `UI` | `Infrastructure\Symfony\{Command, Controller, Form, Routing, Security}` | `Domain`, `Application`, `Infrastructure`, Symfony, UiKit, FormKit, Twig |
| `Bridge` | `Bridge` | `Domain`, `Application`, PSR (incl. HTTP), runtime-setting-contract, the Anthropic SDK, AuditKit, Symfony (Messenger), Symfony contracts (HttpClient) and the outbound URL guard (local vision model engine); never `Infrastructure` |
| `DependencyInjection` | `Infrastructure\Symfony\DependencyInjection`, `NowoDocumentExtractKitBundle` | every layer (composition root) |

`skip_violations` stays empty: transaction-contract's `ConcurrencyConflict` is a framework-free contract type, allowed
in Application by REQ-ARCH-002. The list may only shrink.

## Pipeline flow

### Intake

```
page / command / host handler ─▶ IntakeService::intake(IntakeRequest)
    document type known · idempotency key format · subjects ≤ max_subjects and SubjectAccess::canLink()
    ─▶ size ≤ max_bytes · media type sniffed (HEIC refused unless engines.heic) · pages ≤ max_pages · SHA-256
    ─▶ same idempotency key within 24 h? return it · reusable duplicate? return it
    ─▶ MalwareScanner::scan()  (not Clean ⇒ refused)
    ─▶ SourceFileStore::put() ─▶ write unit { store->insert() } ─▶ audit ─▶ queue->enqueue(id)
```

### Processing

```
queue (sync or ProcessExtraction message) ─▶ ExtractionPipeline::process(id)
    claim: queued / due deferred ─▶ processing, attempts + 1, claimedAt (conditional update on the version)
    ─▶ SourceFileStore::read() ─▶ scratch copy
    ─▶ for each engine in cascade order (EngineRegistry):
           skip when not available or not supported
           remote: kill switch · tenant policy · remote.max_pages · budget reserve() (unless host-metered) · audit
           extract() ─▶ ExtractionUsageRecorded ─▶ settle() / release()
           carry the text read to the next engines
           type->normalise() ─▶ type->validate() ─▶ keep the best candidate
           stop at the first result without errors and confidence ≥ accept_confidence
    ─▶ best candidate: pending_review + PartyMatcher (PartyResolver, ≤ 5 per party)
       none: transient ⇒ deferred (retry_delay) or failed after max_attempts · budget ⇒ deferred until retryAfter ·
             else failed (no_engine)
    ─▶ conditional update on the claimed version (lost race: the newer state wins) ─▶ DocumentExtracted
```

The scratch copy is always removed. The processing lease (`claimedAt` + `routing.processing_lease`) lets
`Maintenance::requeueStalled()` re-queue a document whose worker died, never one still within its lease, so a slow paid
call is not started twice.

### Review and afterwards

```
review page ─▶ guard (actor, tenant, AccessChecker per action and document)
    ─▶ ReviewService::correct() · linkSubject() · unlinkSubject() · approve() · reject()   (version check: DOCX_003)
    ─▶ decision fixes sourcePurgeAfter / dataPurgeAfter ─▶ DocumentApproved / DocumentRejected
consumers ─▶ ExtractionReaderInterface::approved() · ExportService (json, csv)
maintenance ─▶ purge sources · purge data (tombstone) · re-queue stalled · forget retry keys
GDPR ─▶ PersonalData (actor, subject, party key, document, tenant) ─▶ DocumentErased
```

## Statuses

| Status | Meaning | Next |
| --- | --- | --- |
| `queued` | Stored, waiting for the pipeline | `processing` |
| `processing` | Claimed by a worker (lease running) | `pending_review`, `deferred`, `failed`; `queued` again when the lease expired |
| `deferred` | Waiting for a retry (transient failure) or for the budget (`failure = budget`, `retryAfter`) | `processing` (claimable when due) |
| `pending_review` | Read and validated; waiting for a reviewer (the only status that can be corrected, linked by review, decided) | `approved`, `rejected` |
| `approved` | Final; readable through the reader and exportable | — |
| `rejected` | Final | — |
| `failed` | No engine could read it, or attempts exhausted | — |

Every change increments `version`; every write is conditional on the version read.

## Data model

Six tables, all prefixed with `doctrine.table_prefix` (default `nowo_`):

| Table | Primary key | Content |
| --- | --- | --- |
| `document_extraction` | `id` | One row per extraction: tenant, type, status, version, source file (reference, media type, size, SHA-256, pages), uploader, reviewer, winning engine / model / confidence (DECIMAL(4,3)), payload, issues, field confidence, party candidates (JSON text, or ciphertext), failure, attempts, lease, retry time, duplicate-of, idempotency key, region / retention of a remote engine, retention dates |
| `document_extraction_subject` | `extraction_id, subject_type, subject_id` | Links to host records (lookup by any record) |
| `document_extraction_party_key` | `extraction_id, party_key` | SHA-256 of normalised party tax ids, IBANs and e-mails (GDPR search; never the values) |
| `document_extraction_line` | `extraction_id, line_no` | Invoice / receipt lines for queries (DECIMAL(19,4)); not written with a payload cipher |
| `document_extraction_movement` | `extraction_id, line_no` | Statement movements for queries; not written with a payload cipher |
| `document_extract_usage` | `tenant, usage_day` | Calls and pages of the default budget guard per UTC day |

Indexes cover the list (`tenant, status, created_at`), duplicate detection (`tenant, sha256, document_type`), the
maintenance scans (`status, updated_at`; the purge dates), the GDPR lookups (uploader, reviewer, party key, subject)
and the unique idempotency key (`tenant, uploaded_by, idempotency_key`). Column details:
[INSTALLATION.md](INSTALLATION.md#tables-and-columns).

## Persistence

The tables live on the connection of `doctrine.entity_manager` and are written only through DBAL in
transaction-doctrine write units (`DbalWriteRunner` + `ConnectionOnlyRegistry`), replayed on deadlocks and lock
timeouts up to `doctrine.max_replays` times; a lasting conflict surfaces as `CONFLICT_001` / `CONFLICT_002`. They are
mapped read-only with PHP attributes (REQ-ORM-001) so schema tools, migrations and a host's drift gate see them.
`SchemaMetadataListener` adds the table prefix and, on MySQL / MariaDB, binary NO PAD collations on identifier columns.
The `DocumentExtractUsage` entity has a date in its primary key, which the ORM cannot hydrate: read it with DBAL or DQL
scalar queries. Concurrency details: [CONCURRENCY.md](CONCURRENCY.md).

## Host kinds

| Topic | Standard Symfony host | DDD / hexagonal host |
| --- | --- | --- |
| Upload | The review pages, or `IntakeService` from a controller | `IntakeService` from an application command handler |
| Tenant / actor | `tenant.default`; signed-in user identifier | Own `TenantResolverInterface` / `ActorResolverInterface` mapping to its value objects |
| Records | `SubjectRef('expense', '42')` with the default subject access | Own `SubjectAccessInterface` and `PartyResolverInterface` over its read models |
| Storage | Default entity manager; private directory | Own entity manager / connection by config; own `SourceFileStoreInterface` |
| Access | `security.access_roles` / `review_roles` | Own `AccessCheckerInterface` over permission sets |
| AI | Built-in Claude engine with daily caps | Own engine over its AI gateway (`meteredByHost()`), or the built-in one with its own budget guard |
| Events | Symfony listeners, after commit | Listeners in infrastructure translating to its own bus messages |

Both kinds run in the test suite: `BundleWiringTest` (standard defaults; ports and options swapped by configuration;
the mapping on each host's entity manager), the database suite, and the worker-mode test.
