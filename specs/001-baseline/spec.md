# Feature Specification: DocumentExtractKitBundle baseline

**Feature Branch**: `001-baseline`
**Created**: 2026-12-16
**Status**: Baseline of the package up to release 0.2.2 (first written for 0.1.0: core pipeline, engines, review UI, console, Messenger)
**Input**: The 0.1.0 contract (owner answers Q-DX-1 … 12 of 2026-12-16, all as recommended, plus the host-integration
scope addition of the same day), the host port-shape review P-01 … P-20 folded into 0.1.0, and the 0.1.0 source tree.

Related: [`docs/ARCHITECTURE.md`](../../docs/ARCHITECTURE.md), [`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md),
[`docs/USAGE.md`](../../docs/USAGE.md), [`docs/SECURITY.md`](../../docs/SECURITY.md),
[`docs/PRIVACY.md`](../../docs/PRIVACY.md), [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md),
[`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md).

## Summary

DocumentExtractKitBundle reads receipts, invoices and bank statements and returns validated, structured data that a
person reviews before it is final. A file is taken in (sniffed, capped, malware-scanned, stored privately), processed
by an engine cascade (deterministic bank-file parsers, PDF text layer, Tesseract OCR, the opt-in Claude engine, host
engines), normalised into a document type, validated deterministically (sums, tax, check digits, dates, balances) and
left `pending_review`. A reviewer corrects, approves or rejects it on the review pages; approved data is exported as
JSON or CSV and announced by events. The configuration root is `nowo_document_extract_kit` (strict). Main surfaces:
the ports in `src/Domain/Port`, the application services in `src/Application`, the review UI
(`Infrastructure/Symfony/Controller`), the commands `nowo:document-extract:{intake,process,maintain,engines,settings,export,personal-data,mask-cards}`,
the Messenger bridge and the eight tables `<prefix>document_extraction*` / `<prefix>document_extract_usage` (DBAL
writes, read-only mapping).

## User scenarios

### US-01 — Take a document in (Priority: P1)

- **Given** an uploader with `upload` access, **when** they upload a PDF, image or bank file of an allowed type within
  the tenant's size and page caps, **then** it is scanned, stored privately, recorded as `queued` and processed (in
  the request, or through Messenger).
- **Given** a file whose sniffed type is not allowed, too large, with too many pages, empty, or HEIC without `engines.heic`, **when** it is
  uploaded, **then** it is refused with `DOCX_001` and a reason, the refusal is audited and nothing is stored.
- **Given** the scanner reports `infected` or fails, **when** a file is uploaded, **then** it is refused (`infected`,
  `scan_failed`); there is no way to skip the scan.
- **Given** a retried upload with the same idempotency key by the same uploader within 24 h, **when** it arrives,
  **then** the first extraction is returned; two concurrent retries keep one row.
- **Given** a file already uploaded in the tenant, **when** another upload of it arrives, **then** a new extraction is
  created with `duplicateOf`; the earlier one is reused only with `intake.reuse_duplicates`, for the same uploader and
  the same records, and never when rejected, failed or purged.
- **Given** host records to link, **when** the uploader may not link one of them or there are more than
  `intake.max_subjects`, **then** the upload is refused (`subject`).

### US-02 — Extract with the cheapest engine that is good enough (Priority: P1)

- **Given** a Norma 43, CAMT.053, OFX or mapped CSV file, **when** it is processed, **then** the deterministic
  parser produces the statement without OCR or remote calls.
- **Given** a PDF with a text layer, **when** it is processed, **then** the text is read and the next engines get it.
- **Given** a scanned PDF or an image, **when** it is processed, **then** Tesseract reads it (at most
  `engines.tesseract.max_pages` pages) and a text-only engine after it receives the OCR text.
- **Given** routing `prefer: local`, **when** a candidate has no validation error and a confidence at or above the
  tenant's `accept_confidence`, **then** the cascade stops; otherwise the best candidate (fewest errors, then highest
  confidence) is kept.
- **Given** no engine produced a candidate, **when** a failure was transient, **then** the document is deferred and
  retried after `retry_delay`, failing after `max_attempts`; otherwise it fails (`no_engine`).

### US-03 — Use a remote engine only when allowed and paid for (Priority: P1)

- **Given** the env-only kill switch is off, or the tenant did not opt in, or the document has more than
  `remote.max_pages` pages, **when** the cascade reaches a remote engine, **then** it is skipped and the decision is
  audited.
- **Given** the budget guard denies the reservation, **when** no other engine produces a candidate, **then** the
  document is `deferred` with failure `budget` and `retryAfter`, no attempt is spent, `DocumentExtracted` says why,
  and maintenance re-queues it after `retryAfter`.
- **Given** a granted reservation, **when** the call returns, fails after reaching the provider, or never reaches it,
  **then** the reservation is settled with the real usage or released (released only when no connection was made).
- **Given** a host engine that meters itself (`meteredByHost()`), **when** it runs, **then** the bundle guard is not
  asked and its usage event is flagged `hostMetered`; an `EngineBudgetExceededException` from it defers the document.
- **Given** any engine call, **when** it returns, **then** `ExtractionUsageRecorded` is dispatched right away with a
  fresh `usageId`, even if the run's outcome is then lost.

### US-04 — Keep prompt injection harmless (Priority: P1)

- **Given** a document whose text contains instructions, **when** it is sent to Claude, **then** the system prompt
  marks the document as untrusted data, the answer can only be JSON of the type's schema, a refusal or truncation
  fails the call, and the result is normalised, validated and left for human review; no action follows from it.

### US-05 — Review and decide (Priority: P1)

- **Given** a reviewer with `review` access, **when** they open a `pending_review` document, **then** they see the
  source preview next to the fields with confidences, issues, party candidates and linked records (labels rendered
  at view time; hidden when the label port returns null).
- **Given** corrections of scalar fields, **when** they are saved at the version shown, **then** the document is
  normalised and validated again and corrected fields get confidence 1.
- **Given** two reviewers acting on the same version, **when** both submit, **then** the first wins and the second
  gets `DOCX_003` (409, reload).
- **Given** an `approve` decision by an actor with `approve` access, **when** it is saved, **then** the document is
  `approved`, retention starts and `DocumentApproved` is dispatched after the commit; `reject` likewise with
  `DocumentRejected`.
- **Given** a host record the reviewer may link, **when** they link or unlink it at the version shown, **then** the
  link table changes and the action is audited.

### US-06 — Export and consume approved data (Priority: P1)

- **Given** approved documents of a type, **when** an actor with `export` access exports JSON or a CSV table,
  **then** only approved documents they may see are written, with the tenant's CSV dialect and formula cells
  neutralised, and the export is audited with its count.
- **Given** a host consumer, **when** it receives `DocumentApproved`, **then** it reads the typed data through
  `ExtractionReaderInterface::approved()`.

### US-07 — Tenancy and access (Priority: P1)

- **Given** a multi-tenant host with a tenant resolver, **when** a request or a command has no tenant, **then** it is
  refused (404 / invalid) instead of using `tenant.default`.
- **Given** a document of another tenant, **when** its id is requested, **then** the answer is 404.
- **Given** a document the actor may not view, **when** it is requested, **then** the answer is 404; an action they may
  not take answers 403.

### US-08 — Retention and GDPR (Priority: P1)

- **Given** a decided or failed document, **when** maintenance runs after the retention dates, **then** the source file
  is deleted and the extracted data purged, leaving a tombstone row.
- **Given** a data-subject request, **when** the operator runs the personal-data hooks, **then** an actor can be
  exported or erased (id replaced), a host record exported or erased (documents linked only to it deleted, others
  unlinked), a person found by tax id / IBAN / e-mail, a document or a whole tenant erased; each deletion dispatches
  `DocumentErased` and is audited.

### US-09 — Worker mode and contention (Priority: P2)

- **Given** one kernel kept alive and not reset, **when** users of two tenants alternate requests, **then** no answer
  leaks the other's documents, actor or tenant, and memory stays flat.
- **Given** a worker that dies while processing, **when** the processing lease expires, **then** maintenance re-queues
  the document; a document still inside its lease is never re-queued.

### US-10 — Match invoices, orders and delivery notes (Priority: P2, 0.2.1)

- **Given** `three_way_match.enabled` with a key secret, **when** documents of one tenant name the same purchase order
  and supplier, **then** they are proposed to each other with their line issues (codes and line positions only).
- **Given** a proposal, **when** a reviewer confirms or rejects it, **then** the decision is audited and nothing is
  approved, changed or linked to host records.

## Requirements

Code paths are relative to `src/`.

- **FR-CONFIG-001**: strict configuration tree with ranges and cross-field rules; env-only switches (remote kill
  switch, base URL, storage directory, clamd DSN, binaries) never read from the database; `processing_lease` checked
  against the built-in engine timeouts at build — `Infrastructure/Symfony/DependencyInjection/{ConfigurationTree,ServiceDefinitions}.php`.
- **FR-SET-001**: per-tenant settings through `DocumentExtractKitConfigProviderInterface`, clamped on every call;
  runtime-setting bridge (instance-wide); settings catalogue and command — `Application/{Settings,SettingsCatalog}.php`,
  `Infrastructure/Config`, `Bridge/RuntimeSetting`, `Infrastructure/Symfony/Command/SettingsCommand.php`.
- **FR-TENANT-001**: opaque `TenantId`; `tenant.required` fails closed — `Domain/Model/TenantId.php`,
  `Infrastructure/Symfony/Security/DefaultTenantResolver.php`, `Infrastructure/Symfony/Command/TenantOption.php`.
- **FR-INTAKE-001**: sniffed media type allow-list, size / page / subject caps (PDF pages counted with `pdfinfo`,
  refused when unknown), HEIC refused unless `engines.heic.enabled` (FR-ENGINE-006), scan before store, audit of every outcome —
  `Application/{IntakeService,IntakeRequest,MediaTypes}.php`, `Domain/Port/{PdfInspectorInterface,PdfFacts}.php`,
  `Infrastructure/Engine/PdfInfoInspector.php`.
- **FR-INTAKE-002**: idempotency key (tenant + uploader, 24 h, unique key) and `duplicateOf` / scoped reuse; 0.2: the
  key is bound to a request fingerprint (file SHA-256, type, sorted records), another request with the same key is
  refused (`idempotency_conflict`) — `Application/{IntakeService,IntakeOutcome}.php`,
  `Infrastructure/Dbal/DbalExtractionStore.php`.
- **FR-SCAN-001**: mandatory malware scan, fail closed; clamd default — `Domain/Port/{MalwareScannerInterface,ScanVerdict}.php`,
  `Infrastructure/Scanner/ClamdScanner.php`.
- **FR-STORE-001**: private source store keyed by tenant hash and id, tenant on read / delete, stream reads, scratch
  copies — `Domain/Port/{SourceFileStoreInterface,ScratchFilesInterface}.php`, `Infrastructure/Storage`,
  `Infrastructure/Support/TempFiles.php`.
- **FR-ENGINE-001**: engine port with kind, per-tenant availability / region / retention, `meteredByHost()`,
  `estimate()`; autoconfigured tag; base class — `Domain/Port/DocumentExtractorInterface.php`,
  `Domain/Extraction`, `Application/EngineRegistry.php`.
- **FR-ENGINE-002**: deterministic parsers Norma 43, CAMT.053, OFX, CSV mappings — `Infrastructure/Engine/*Parser.php`,
  `Infrastructure/Engine/CsvMapping.php`. A Norma 43 file with several accounts gives one sibling extraction per further
  account (`split_group` / `split_part`, written with the first one's outcome, `engines.norma43.split_accounts`,
  `max_accounts`) — `Application/ExtractionPipeline.php`.
- **FR-ENGINE-003**: PDF text and Tesseract OCR through external programs with timeouts —
  `Infrastructure/Engine/{PdfTextEngine,TesseractEngine}.php`, `Infrastructure/Process`.
- **FR-ENGINE-004**: Claude engine through the official SDK, structured output, stop reason first, untrusted-document
  system prompt, no exception chaining, no redirects, size and time caps, https base URL checked per call —
  `Bridge/Anthropic`, `Bridge/Http`.
- **FR-ENGINE-005** (0.2): local vision model engine over an OpenAI-compatible endpoint, kind `remote` (budget
  skippable with `count_in_budget: false`), dedicated outbound URL guard per call with the checked address pinned, no
  redirects, size and time caps, env-only `allow_private` / `allow_http`, strict schema shape check of the answer, PDF
  pages rendered out of process — `Bridge/OpenAiCompatible`, `Domain/Port/{PdfPageRendererInterface,OpenAiCompatibleSettingsInterface}.php`,
  `Domain/Type/SchemaConformance.php`, `Infrastructure/Engine/PopplerPageRenderer.php`.
- **FR-ENGINE-006** (0.2): HEIC / HEIF converted to a private PNG copy before the engines, opt-in
  (`engines.heic.enabled`), by the external libheif programs under `prlimit` from an argument list, in a private
  directory always removed; size, declared-dimension and libheif-version checks before decoding, PNG magic and
  dimension checks after; no in-process fallback (`converter`, `image_too_large`, `image_unreadable`,
  `converter_failed`) — `Domain/Port/ImageConverterInterface.php`, `Infrastructure/Engine/HeifConverter.php`,
  `Application/ExtractionPipeline.php`.
- **FR-PIPE-001**: claim with lease (renewed atomically before every paid call), cascade in routing order with text
  chaining, accept threshold, best candidate, outcome fenced by the claimed version, a capped remote engine kept as a
  review note — `Application/{ExtractionPipeline,Claim,ClaimLostException}.php`.
- **FR-BUDGET-001**: reserve / settle / release with `BudgetDecision`; deferral without spending an attempt; default
  daily DBAL guard — `Domain/Port/{ExtractionBudgetGuardInterface,BudgetRequest,BudgetDecision}.php`,
  `Infrastructure/Dbal/DbalBudgetGuard.php`, `Domain/Exception/EngineBudgetExceededException.php`.
- **FR-TYPE-001**: document types with JSON schema, `schema_version`, normalisation, CSV columns and validators;
  host types by tag — `Domain/Type`, `Domain/Document`, `Application/DocumentTypeRegistry.php`.
- **FR-TYPE-002** (0.2.1): the types `purchase_order` and `delivery_note` with their documents and lines, text finders,
  validation and CSV tables; a delivery note has no prices — `Domain/Type/{PurchaseOrderType,DeliveryNoteType}.php`,
  `Domain/Document/{PurchaseOrder,OrderLine,DeliveryNote,DeliveryLine}.php`.
- **FR-TWM-001** (0.2.1): three-way match, off by default: documents of one tenant grouped by an HMAC-SHA256 order key
  under the env-only `three_way_match.key_secret`, pairs proposed when the suppliers agree, line issues
  `not_ordered`, `price_mismatch`, `quantity_mismatch`, `not_delivered`, `too_many_lines`; refreshed in the write unit
  of every extraction write — `Application/ThreeWayMatcher.php`, `Domain/Model/ThreeWayMatch.php`.
- **FR-TWM-002** (0.2.1): a reviewer confirms or rejects a proposal (review page and REST API); audited as `match`;
  a proposal is shown only when the viewer may view the other document — `Domain/Model/{MatchDecision,ThreeWayMatch}.php`.
- **FR-TWM-003** (0.2.1): store port and DBAL default for order keys and proposals, every read scoped to the tenant;
  tables `document_extraction_match` and `document_extraction_order_key` — `Domain/Port/ThreeWayMatchStoreInterface.php`,
  `Infrastructure/Dbal/DbalThreeWayMatchStore.php`, `Infrastructure/Doctrine/Entity/DocumentExtraction{Match,OrderKey}.php`.
- **FR-MASK-001** (0.2.1): `nowo:document-extract:mask-cards` rewrites card numbers of rows stored before 0.2 as
  masked, in batches, resumable, per tenant, with `--dry-run`, each row only at the version read and without raising
  it — `Infrastructure/Dbal/DbalCardMasker.php`, `Infrastructure/Symfony/Command/MaskCardsCommand.php`.
- **FR-VALID-001**: deterministic validation and confidence scale (0..1, three decimals, error fields capped) —
  `Domain/Validation`, `Domain/Support/Decimal.php`. Card numbers (Luhn-valid runs of 13 to 19 digits) keep their last
  four digits in every type before anything is stored, logged, exported or handed on — `Domain/Support/PanMasker.php`.
- **FR-PARTY-001**: party candidates (≤ 5, reasons), never stored labels, keyed party search keys (HMAC-SHA256 with an
  env-only secret, tenant-bound, key id for rotation) — `Domain/Port/PartyResolverInterface.php`,
  `Domain/Model/PartyMatch.php`, `Domain/Document/PartyKeys.php`, `Application/PartyMatcher.php`.
- **FR-SUBJ-001**: up to `max_subjects` host records in a link table, lookup by any, versioned link / unlink,
  `canLink()` and view-time labels — `Domain/Model/SubjectRef.php`, `Domain/Port/SubjectAccessInterface.php`,
  `Application/ReviewService.php`.
- **FR-REVIEW-001**: corrections, approve, reject on the version shown; `DOCX_003` on a stale version; retention
  dates at decision; 0.2: rows of the lists a type opens (`AbstractDocumentType::editableCollections()`) added,
  changed, moved and removed on the version shown, whole payload re-validated, audit with counts, `DocumentCorrected`
  — `Application/ReviewService.php`, `Domain/Exception/StaleExtractionException.php`, `Domain/Event/DocumentCorrected.php`.
- **FR-AUTO-001** (0.2): fenced auto-approval, off by default (configuration switch, tenant, type), only listed engines
  (bank-file parsers by default), every material field filled (0.2.1, `material_missing`), no issue of any severity (a masked card number is a warning), no duplicate, no
  ambiguous party, a clean split file, an optional amount ceiling, a read-confidence threshold of 0.90 at least; written
  in the pipeline's write unit as a conditional status change on the `pending_review` version; audited as `approve` /
  `automatic`, `DocumentApproved::$automatic`; reopen within `reopen_hours` by a reviewer with `approve` access
  (audited, `DocumentReopened`) — `Application/AutoApproval.php`, `Application/ReviewService.php`,
  `Domain/Port/{AbstractTenantPolicy,AutoApprovalSettingsInterface}.php`, `Domain/Event/DocumentReopened.php`.
- **FR-UI-001**: review pages on UiKit + FormKit with CSRF (checked at build), source preview with CSP, translations —
  `Infrastructure/Symfony/{Controller,Form,Routing}`, `Infrastructure/Symfony/DependencyInjection/Compiler/CsrfProtectionPass.php`,
  `Resources/views`, `Resources/translations`.
- **FR-API-001** (0.2): REST API under `<api.path_prefix>/document-extract/v1` (upload, keyset list, status, typed
  result, corrections, approve / reject, links; no source download), 401 without `Authorization`, the same guard,
  services and audit as the pages, `ETag` / `If-Match` versioning (428 / 409), problem+json with static details,
  optional rate limiter, OpenAPI 3.1 contract — `Infrastructure/Symfony/Controller/{DocumentExtractApiController,ApiProblem,ApiOptions}.php`,
  `Application/ApiDocumentPresenter.php`, `Domain/Model/ListCursor.php`, `Infrastructure/Symfony/Routing/DocumentExtractRouteLoader.php`.
- **FR-ACCESS-001**: `can(actor, tenant, action, ?document)` for view, upload, review, approve, link, erase, export;
  default role checker; guard (404 / 403) — `Domain/Port/{AccessCheckerInterface,DocumentAction}.php`,
  `Infrastructure/Symfony/Security`.
- **FR-EXPORT-001**: JSON and CSV exports of approved data, per-row access filter, formula injection neutralised,
  host formatters by tag — `Application/ExportService.php`, `Infrastructure/Export`, `Domain/Port/ExportFormatterInterface.php`.
- **FR-EVT-001**: events after commit with `eventId`, `occurredAt`, `extractionVersion`; `DocumentExtracted` also for
  deferred; usage events per call with `usageId` — `Domain/Event`.
- **FR-READ-001**: `ExtractionReaderInterface::approved()` returning a typed `ApprovedDocument` —
  `Domain/Port/ExtractionReaderInterface.php`, `Application/ExtractionReader.php`.
- **FR-QUEUE-001**: Messenger bridge (id-only message, `DelayStamp`, optional transport, idempotent handler);
  synchronous fallback — `Bridge/Messenger`, `Infrastructure/Support/SynchronousQueue.php`.
- **FR-MAINT-001**: purge sources and data (tombstone), re-queue stalled / due budget deferrals / expired leases,
  forget idempotency keys — `Application/Maintenance.php`, `Infrastructure/Symfony/Command/MaintenanceCommand.php`.
- **FR-GDPR-001**: export / erase by actor (per tenant, or every tenant on request), subject, party key, document,
  tenant; erasing one part of a split file erases every part; erasures drain in bounded batches and report what remains; `DocumentErased` — `Application/{PersonalData,ErasureResult}.php`,
  `Infrastructure/Symfony/Command/PersonalDataCommand.php`.
- **FR-CIPHER-001**: optional payload encryption at rest bound to tenant and extraction id; line / movement tables not
  written with a cipher; an unreadable row fails closed — `Domain/Port/PayloadCipherInterface.php`,
  `Infrastructure/Dbal/{ExtractionRowMapper,UnreadablePayloadException}.php`.
- **FR-AUDIT-001**: audit port, PSR-3 sink, AuditKit bridge when its recorder exists — `Domain/Audit`,
  `Domain/Port/DocumentExtractAuditSinkInterface.php`, `Application/Auditor.php`, `Infrastructure/Support/PsrLogAuditSink.php`,
  `Bridge/AuditKit`, `Infrastructure/Symfony/DependencyInjection/Compiler/AuditSinkPass.php`.
- **FR-CONC-001**: DBAL write units (transaction-doctrine), conditional updates on `version`, `CONFLICT_001` /
  `CONFLICT_002` with `X-Conflict-Code` — `Domain/Port/WriteRunnerInterface.php`, `Infrastructure/Dbal`.
- **FR-PERSIST-001**: eight tables with prefix, read-only PHP attribute mapping on a chosen entity manager, exact
  identifier columns — `Infrastructure/Doctrine`, `NowoDocumentExtractKitBundle.php`.
- **FR-CLI-001**: commands intake, process, maintain, engines, settings, export, personal-data, mask-cards —
  `Infrastructure/Symfony/Command`.
- **FR-ERR-001**: stable error codes `DOCX_001` … `DOCX_009` with static messages — `Domain/Exception`.

## Port review mapping (P-01 … P-20)

| Item | Request | Where in 0.1.0 |
| --- | --- | --- |
| P-01 | Opaque tenant id; refuse a null tenant in multi-tenant hosts | `TenantId`, `tenant.required` (FR-TENANT-001) |
| P-02 | Every tenant-dependent setting takes the tenant | `DocumentExtractKitConfigProviderInterface` (FR-SET-001) |
| P-03 | Messenger bridge with id-only message, `DelayStamp`, real lease | `Bridge/Messenger`, `routing.processing_lease`, `claimed_at` (FR-QUEUE-001, FR-PIPE-001) |
| P-04 | Budget reserve / settle / release with a reasoned decision | `BudgetDecision`, `BudgetRequest` with actor, kind, tokens (FR-BUDGET-001) |
| P-05 | Host-metered engines; cap refusal defers | `meteredByHost()`, `EngineBudgetExceededException` → `deferred` (FR-BUDGET-001) |
| P-06 | Usage events with id and attempt, right after the call, at least once | `ExtractionUsageRecorded::$usageId`, `$attempt` (FR-EVT-001) |
| P-07 | Cost estimated flag, latency, failure reason, ISO 4217 currency, integer micros | `EngineUsage`, `ExtractionUsageRecorded` (FR-EVT-001) |
| P-08 | The uploader travels with the work | `ActorId` on input, budget request, usage event, party resolver (FR-PIPE-001) |
| P-09 | Text read so far passed to the next engines | `ExtractionInput::withText()` in the cascade (FR-PIPE-001) |
| P-10 | Per-tenant engine availability, region, retention | `isAvailable/region/retention(TenantId)`, stored on the extraction (FR-ENGINE-001) |
| P-11 | Idempotency key; duplicates never cross uploaders | `idempotencyKey`, `duplicateOf`, `intake.reuse_duplicates` (FR-INTAKE-002) |
| P-12 | Several host records per document | link table, `intake.max_subjects` (FR-SUBJ-001) |
| P-13 | Party candidates with reasons, no stored label, email and country | `PartyMatch`, `Party` (FR-PARTY-001) |
| P-14 | One confidence scale, `DECIMAL(4,3)`, three decimals | `ValidationReport` (FR-VALID-001) |
| P-15 | Event envelope; `DocumentErased`; read port | `Domain/Event`, `ExtractionReaderInterface` (FR-EVT-001, FR-READ-001) |
| P-16 | Access per document; approve, link, erase actions; `canLink()` | `AccessCheckerInterface`, `DocumentAction`, `SubjectAccessInterface` (FR-ACCESS-001) |
| P-17 | Audit port with AuditKit bridge | FR-AUDIT-001 |
| P-18 | Erase / export by subject and tenant, party search, data retention, payload cipher | FR-GDPR-001, FR-MAINT-001, FR-CIPHER-001 |
| P-19 | Tenant on source read / delete, stream reads; scanner verdict from the host store | `SourceFileStoreInterface` (FR-STORE-001, FR-SCAN-001) |
| P-20 | Worker safety, `routing.prefer: local`, own CHANGELOG, `DocumentExtracted` for deferred | No memo (so no `ResetInterface`); default `local`; FR-EVT-001 |

## Accepted deviations (0.1.0)

HEIC refused; OCR through `pdftoppm` + `tesseract`; no outbound URL guard because nothing fetches URLs; stale review
answers `DOCX_003`; cost null / estimated unless the engine supplies it; only the first Norma 43 account; scalar
corrections only in the UI; StorageKit and DoctrineEncrypt are aliased ports, not bridges; the runtime-setting bridge
is instance-wide; retention dates fixed at decision time; engines read a scratch copy; the DBAL guard's `settle()` is a
no-op; budget deferrals re-queued by maintenance; the usage entity is read with DBAL / DQL scalars; `findIban` needs a
separator after the IBAN; with `allow_unauthenticated` and no SecurityBundle the host sets `security.access_checker`.

## Assumptions

- Hosts run the poppler tools (`pdfinfo`, `pdftotext`, `pdftoppm`) and `tesseract` for the local engines; without
  `pdfinfo` PDF uploads are refused. `prlimit` (util-linux) is used when present.
- Hosts that turn on party search provide an env-only secret of at least 32 bytes; hosts that need encryption at rest
  provide an authenticated `PayloadCipherInterface` and encrypt source files in their own store.
- Production runs with Messenger and an async transport; the synchronous default is for development and small hosts.
- The default budget guard caps calls and pages, not spend; money caps are a host guard.
- Host ids (actor, subject) are opaque strings; tenant ids are opaque and resolved by the host.

## Validation commands

```bash
make cs-check                # php-cs-fixer (dry run)
make phpstan                 # PHPStan level max + FrankenPHP rules
make rector-dry              # Rector (dry run)
make deptrac                 # layer rules (REQ-ARCH-002)
make igor                    # worker-mode audit, inline @igor-ignore reasons only
make validate-phpdoc
make validate-translations
make test-coverage-100       # PHPUnit, 100 % of src/
make test-with-db            # database suite on MySQL 8.4, MariaDB 11.4, PostgreSQL 17
make release-check           # all of the above + demo smoke and e2e
```

## Success criteria

- **SC-001**: 100 % coverage of `src/`, PHPStan level max with the FrankenPHP rulesets, Deptrac and Igor green.
- **SC-002**: the database suite passes on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 17; the two-connection race
  tests (same-version review, idempotency key, daily cap, held lock) pass on the three servers.
- **SC-003**: with the defaults no document is sent to a remote engine.
- **SC-004**: another tenant's id always answers 404; a document the actor may not view answers 404.
- **SC-005**: no log, exception, event or audit entry contains document text or field values.
- **SC-006**: the worker tests show no crossed actor, tenant or document and less than 512 KiB memory growth over 100
  requests.
- **SC-007**: after an erasure nothing the GDPR export returned remains readable, and `DocumentErased` was dispatched.
- **SC-008**: [code-inventory.md](code-inventory.md) maps **246/246** production files under `src/` (every file, none
  unmapped) to the requirements above.

## Key entities

`Extraction` (status, version, source file, uploader / reviewer, engine, model, confidence, payload, issues, field
confidence, party matches, subjects, duplicate of, idempotency key, region, retention, retention dates),
`SourceFile`, `SubjectRef`, `PartyMatch`, `Receipt`, `Invoice` (`InvoiceLine`, `TaxLine`, `Party`), `BankStatement`
(`Movement`), `Issue`, `ValidationReport`, `EngineCandidate`, `EngineUsage`, `BudgetDecision`, `AuditEntry`. Tables:
`document_extraction`, `document_extraction_subject`, `document_extraction_party_key`, `document_extraction_line`,
`document_extraction_movement`, `document_extraction_match`, `document_extraction_order_key`, `document_extract_usage`
(with the configured prefix).

## Non-goals

Cost dashboards, further cloud engines (see [`docs/ROADMAP.md`](../../docs/ROADMAP.md)). Never: engines that train on
submitted data, actions taken from document content, auto-created or auto-linked host records.
