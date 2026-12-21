# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Table of contents

- [[Unreleased]](#unreleased)
- [[0.2.2] - 2026-12-21](#022---2026-12-21)
- [[0.2.1] - 2026-12-21](#021---2026-12-21)
- [[0.2.0] - 2026-12-20](#020---2026-12-20)
- [[0.1.1] - 2026-12-16](#011---2026-12-16)
- [[0.1.0] - 2026-12-16](#010---2026-12-16)

## [Unreleased]

## [0.2.2] - 2026-12-21

### Security

- **Remote calls that were cut now count towards the daily cap** (both remote engines). A call that ran into its time
  limit, or whose connection was lost after the request was sent, gave its budget reservation back and was tried again,
  so a tenant could go over `remote.daily_calls` and `remote.daily_pages`. The reservation is now released only when no
  connection was made; when that cannot be known, the call counts. Such a call fails with the reason `timeout` when it
  used up its time limit, otherwise `connection`. With curl or PHP streams every call also opens its own connection, so
  that a request is not sent a second time over a connection that was kept.
- **The Claude engine no longer follows redirects.** A `307` or `308` answer made it send the document to the address in
  the answer. Any 3xx answer now fails the call (`redirect`, not retried), as in the local vision model engine.

### Fixed

- **Claude engine: long generations were cut after `connect_timeout`** (10 s by default). The option was passed to
  HttpClient as `timeout`, which is the idle timeout, and the API sends no byte while the model generates. The call may
  now stay silent for the whole `engines.anthropic.timeout` (default 120 s), which still bounds it in total.
- **`%env(…)%` works in `base_url`** of both remote engines; the container did not build with it. The resolved URL is
  checked on every call with the rules of a literal one (https only for the Claude engine): with a URL that is not
  allowed the engine is not available and nothing is sent.
- **`%env(…)%` works as the whole `scanner.clamd.dsn`**, as README and INSTALLATION show it; the container did not build
  with it. The resolved DSN is checked on every scan with the rule of a literal one: with a value that is not allowed
  every upload is refused with `scan_failed`, and the value is not printed.
- A port above 65535 is refused in `base_url` of both remote engines and in `scanner.clamd.dsn`. The Claude engine used up
  a call of the daily cap with such a URL although nothing was sent.
- The answer of the Claude engine is read up to 4 MiB; a larger one fails with `too_large`.
- SECURITY listed two retries for the Claude engine; it makes none inside a call.

### Changed

- `engines.anthropic.connect_timeout` is still accepted and validated but has no effect: the HttpClient versions the
  bundle supports have no common connect timeout (`max_connect_duration` exists only since 8.1). An unreachable API
  address that drops packets now holds the worker for up to `timeout` per attempt.

## [0.2.1] - 2026-12-21

### Added

- **Purchase order and delivery note types** (0.2.1 slice S8): `purchase_order` (number, order and delivery dates,
  currency, buyer, supplier, lines with item code, quantity, unit price and amount, totals) and `delivery_note`
  (number, purchase order number, delivery date, supplier, customer, lines with item code, quantity and unit), with
  text finders, validation (line amounts, totals, the new `DELIVERY_BEFORE_ISSUE` and `NEGATIVE_QUANTITY` errors),
  parties, CSV tables (`header`, `lines`), editable fields and lines, review labels in every locale and their
  canonical schemas in the OpenAPI document.
- **Invoice `order_number`**: the purchase order an invoice answers (found after "Su pedido", "Nº pedido",
  "Purchase order", "P.O."), editable, at the end of the invoice CSV `header` table. Additive: schema version 1.
- **Three-way match** (`three_way_match.enabled`, off by default; new `ThreeWayMatcher`): invoices, purchase orders and
  delivery notes of one tenant that name the same purchase order (normalised) and the same supplier (tax id, else
  name) are proposed to each other, with their line issues `quantity_mismatch`, `price_mismatch` (beyond
  `three_way_match.price_tolerance`, or another currency), `not_delivered` and `not_ordered` (codes and line positions
  only, never values; delivered quantities summed over the delivery notes not rejected), and `too_many_lines` for a
  pair with a document above `three_way_match.max_lines` (default 200, at most 500), which is not compared line by
  line. Lines pair through hash maps and the delivered sums are computed once per group, so a rebuild is linear in the
  lines (ZNV-L1). Proposals follow every pipeline and review write in the same write unit, at most
  `three_way_match.max_group` documents per order (default 20, at most 50). The order key is an HMAC-SHA256 under the
  new env-only `three_way_match.key_secret` (at least 32 bytes, required when the match is on; ZNV-L2), over letters
  and digits of any script after NFC, ASCII digits and full upper case (`ß` → `SS`); a number holding any `*` (a
  masked card number) gets no key. Purchase orders and delivery notes without any line get the warning `NO_LINES`,
  which, like every warning, refuses the automatic approval. Two write units saving the same
  proposal at once both succeed (an upsert; ZNV-L3). A
  reviewer confirms or rejects each one on the review page (new section *Matching documents*, route
  `nowo_document_extract_kit_match`) or through the REST API (`GET /documents/{id}/matches`,
  `POST /documents/{id}/matches/{related}/{confirm|reject}` with `If-Match`); a decision is audited as `match` with the
  related id and the decision, and approves, changes or links nothing. Strictly tenant-scoped, and only proposals whose
  other document the viewer may view are shown or answered (404 otherwise), like `duplicate_of` and `split_group`.
  New tables `document_extraction_match` and `document_extraction_order_key` (UPGRADING), new port
  `ThreeWayMatchStoreInterface` (DBAL by default), new `AuditEntry::MATCH`.
- **`nowo:document-extract:mask-cards`** (ZNT-I1): rewrites the card numbers of rows stored by 0.1 masked, in the
  stored JSON (encrypted again with a payload cipher) and in the line / movement query rows. Batched (`--batch`,
  `--max-batches`), resumable (`--after=<id>`), per tenant (`--tenant`), with `--dry-run`; each row only if it is
  still at the version read, without raising it, so it is safe while the application runs. The line and movement texts
  are rebuilt from the masked payload, so a card number cut by their 500-character limit is masked too (ZNV-I5).
  Prints and logs counts only. New `DbalCardMasker`.
- `AbstractDocumentType::autoApprovalFields()`: the material fields of a type (empty by default; host types opt in).

### Changed

- **New direct requirement `symfony/polyfill-intl-normalizer` `^1.31`**: the three-way match normalises purchase
  order numbers to NFC with `Normalizer`, which no longer depends on `ext-intl` or on another package pulling the
  polyfill in (no change for hosts that already have it; the resolved version is 1.43.0).
- **Auto-approval material fields** (owner decision B): an empty material field (amounts, dates, IBAN, counterparty of
  each built-in type) refuses the automatic approval with the new reason `material_missing`, whatever the read
  confidence (ZNV-L4): every scalar material field must hold a value, and every row of a list each material field of
  its rows. It also counts as 0 in the read confidence compared with `auto_approval.min_confidence`. The audit entry of
  an automatic approval records that read confidence. New `AutoApproval::materialMissing()`.
- The build warning for engines that are not bank-file parsers in `auto_approval.engines` is logged only when
  `auto_approval.document_types` lists a host type: the built-in types are now gated by their material fields.
- `PanMasker` reads non-ASCII decimal digits from a constant table of the Unicode digit runs (ZNT-v-I3), walking back
  only for a digit outside it.

## [0.2.0] - 2026-12-20

### Added

- **Corrections of lines, taxes and movements** (0.2.0 slice S1). Reviewers add, change, move and remove rows of the
  lists a document type opens to editing: invoice and receipt `lines` and `taxes`, bank statement `movements`. New
  `ReviewService::addRow()`, `editRow()` (values and, optionally, a new position in one versioned write) and
  `removeRow()`, plus `ReviewService::collections()` (the editable lists of a type with their row fields and maximum).
  Each change names the version the reviewer saw (`DOCX_003` on a newer one, so two reviewers never overwrite each
  other), normalises and validates the whole payload again, keeps the field confidence with its row when rows shift
  (changed or added fields get confidence 1), rewrites the `line` / `movement` query rows in the same write unit and is
  audited as `correct` with counts only (`collection`, `rows_added`, `rows_removed`, `rows_changed`), never values.
  Lists are capped (`Invoice::MAX_LINES`, new `Invoice::MAX_TAXES`, `BankStatement::MAX_MOVEMENTS`).
- `AbstractDocumentType::editableCollections()`: `collection => max rows`, empty by default (additive; host types opt
  in). The row fields are the `<collection>.*.<field>` paths of `editableFields()`. `DocumentTypeInterface` is unchanged.
- **Event `DocumentCorrected`** after every correction (header fields or rows): ids, `fieldsChanged`, `collection`,
  `rowsAdded`, `rowsRemoved`, `rowsChanged`; never values.
- **Review page row tables and the row dialog** (REQ-UI-001 modals rule 8). Each editable list is a table of its own,
  paged by `ui.per_page` (`?<collection>_page=`), so a long statement never renders thousands of rows. *Add a row*,
  *Edit* and *Remove* are plain links to new pages (`GET/POST {prefix}/{id}/rows/{collection}/add`,
  `/{index}/edit`, `/{index}/remove`; routes `nowo_document_extract_kit_row_add|row_edit|row_remove`) that open in one
  deferred row dialog (UiKit remote form dialog, `X-Nowo-Dialog` fragment, `422` re-render, `204` + `X-Nowo-Redirect`).
  Removing asks a confirm that names the row's values. Openers carry the version shown (`?version=`): a list that
  changed since answers `409` `DOCX_003` instead of touching another row. Access `review`, tenant scoped (another
  tenant's document, an unknown list or row answer `404`), CSRF `nowo_document_extract_kit`. New FormKit form
  `RowType`, templates `row.html.twig`, `_row_fragment.html.twig`, `_row_summary.html.twig`; translations in the 10
  locales. Demo: Playwright spec `rows.spec.ts`.

- **REST API** (0.2.0 slice S2) under `<api.path_prefix>/document-extract/v1` (`api.enabled: false` by default; routes
  imported with `type: nowo_document_extract_kit_api`, named `nowo_document_extract_kit_api_*`, stateless): upload
  (`POST /documents`, multipart, `Idempotency-Key`; 202, or 200 for an idempotent retry), keyset list
  (`GET /documents`, filters `status`, `type`, `from`, `to`, `limit`, `cursor`), status, typed result as JSON or a CSV
  table (`Accept: text/csv`, `?table=`), corrections (`PATCH`, one of `fields` as a JSON Merge Patch, `add`, `edit`,
  `remove`), approve / reject and link / unlink (`POST` / `DELETE /documents/{id}/subjects`). No source download
  (Q-DX2-1). Same guard, access checker, tenant resolver, subject access, intake limits, audit and Application
  services as the pages. Answers carry `ETag: "v<version>"`; writes need `If-Match` (missing: 428, stale: 409
  `DOCX_003`). A request without an `Authorization` header answers 401 (`api.require_authorization_header: true`,
  Q-DX2-2). Optional host rate limiter (`api.rate_limiter`, key tenant + actor, 429 + `Retry-After`, audited).
  Errors are `application/problem+json` with static details. New `DocumentExtractApiController`, `ApiProblem`,
  `ApiOptions`, `Application\ApiDocumentPresenter`; container parameter `nowo_document_extract_kit.api_prefix`;
  OpenAPI 3.1 contract in `docs/openapi/v1.yaml` (checked by a contract test); guide in `docs/API.md`.
- **Idempotency conflict** (Q-DX2-3): new column `document_extraction.request_fingerprint` (SHA-256 of file SHA-256,
  type and sorted records). The same idempotency key with another file, type or set of records is refused with the
  new intake reason `idempotency_conflict` (`IntakeRefusedException::IDEMPOTENCY_CONFLICT`, translated in the 10
  locales), also when a concurrent retry won the insert. Rows of 0.1 compare by key only.
- `IntakeService::submit()` returning `IntakeOutcome` (extraction + `created`), `ExtractionStoreInterface::searchAfter()`
  and `ExtractionQueries::after()` (keyset list with date bounds), `Domain\Model\ListCursor` (opaque cursor),
  `ExportService::exportOne()` (one extraction in a registered format).
- **Local vision model engine** `openai_compatible` (0.2.0 slice S3; `engines.openai_compatible.enabled: false` by
  default): `Bridge\OpenAiCompatible\OpenAiCompatibleExtractor` sends the document as page images to a model the host
  runs behind an OpenAI-compatible endpoint (`POST {base_url}/chat/completions`) and asks for the type's JSON schema
  (`structured_output`: `json_schema` with `strict: true`, or `json_object` with the schema in the instructions). Kind
  `remote` (Q-DX2-4): kill switch, tenant opt-in, page cap and budget apply; `count_in_budget: false` skips the budget
  only (`meteredByHost()`). JPEG, PNG and WebP are sent as `data:` URLs after a header-only pixel check; PDFs are
  rendered to PNG with `pdftoppm` under the OCR limits (new port `PdfPageRendererInterface`, adapter
  `Infrastructure\Engine\PopplerPageRenderer`); a PDF longer than `max_pages` is not sent to it. The answer must end
  with `finish_reason` `stop` and be one JSON object of exactly the schema's shape (new `Domain\Type\SchemaConformance`),
  else the call fails with a static reason; then the type normalises and validates it and a person reviews it.
- **Outbound protections of the local model engine** in `Bridge\OpenAiCompatible\OpenAiCompatibleClient`: env-only
  `base_url` (https; plain http only with `allow_http` and `allow_private`, Q-DX2-5; no user info, query or fragment),
  a dedicated `nowo-tech/outbound-url-guard-bundle` guard instance with its own env-only `allow_private` (cloud metadata
  always refused), the checked address pinned for the connection, environment proxies ignored, `max_redirects: 0`, one
  total `timeout`, the answer capped at `max_response_bytes` (declared or streamed). The HTTP client's exceptions are
  never chained; failures carry static reasons (`unsafe_url`, `redirect`, `rejected`, `rate_limited`, `provider_error`,
  `timeout`, `connection`, `too_large`, `invalid_output`, `truncated`, `refused`, `unexpected_stop`).
- Runtime settings `openai_compatible_model` and `openai_compatible_api_key` (secret, at most 512 bytes) and the new
  port `OpenAiCompatibleSettingsInterface` (`openAiCompatibleModel()`, `openAiCompatibleApiKey()`): a
  `settings_provider` that also implements it answers them per tenant, otherwise the bundle configuration or the
  runtime settings do (`Settings::openAiCompatibleModel()`, `openAiCompatibleApiKey()`, new optional last constructor
  argument `$engineSettings`). `ConfiguredConfigProvider` and `RuntimeSettingConfigProvider` implement it. The
  settings catalogue lists them and the env-only `openai_compatible_base_url`, `openai_compatible_allow_private`,
  `openai_compatible_allow_http`.
- Configuration `engines.openai_compatible` (`enabled`, `base_url`, `allow_private`, `allow_http`, `api_key`, `model`,
  `structured_output`, `count_in_budget`, `max_pages`, `max_tokens`, `timeout`, `max_response_bytes`, `region`,
  `retention`). Build rules: `enabled` needs `symfony/http-client`, `nowo-tech/outbound-url-guard-bundle` and a
  `base_url`; `allow_http` needs `allow_private`; a plain http `base_url` needs `allow_http`; `api_key` must be null or
  an `%env(…)%` placeholder (a literal key would show in config dumps). The processing lease check counts the engine's
  timeout.

- **New document types** (0.2.0 slice S4): `transfer_receipt` (ordering party, beneficiary with IBAN and BIC, amount,
  currency, execution date, remittance information, end-to-end id, scheme; checks: party IBANs and tax ids, BIC,
  amount above zero, execution date not in the future), `card_statement` (issuer, last four card digits, holder,
  period, previous and new balance, amount due and payment due date, `movements` with date, merchant, amount, currency
  and original amount; checks: previous balance + movements = new balance, amount due not above the new balance,
  period order, movement dates in the period) and `utility_bill` (supplier, customer with the direct-debit IBAN,
  number, issue and due dates, supply address, supply point id (CUPS), billing period, consumption, subtotal, taxes,
  total; checks: CUPS control letters, party tax ids and IBANs, taxes and totals, due date and period order). Editable
  lists: card statement `movements`, utility bill `taxes`. Each type gives the JSON schema and prompt the model engines
  use and its CSV tables. New `Domain\Validation\BicValidator` and `CupsValidator`; issue codes
  `AMOUNT_NOT_POSITIVE`, `DATE_IN_FUTURE`, `BIC_INVALID`, `AMOUNT_DUE_EXCEEDS_BALANCE`, `CUPS_INVALID`; translations
  in the 10 locales. The OpenAPI contract describes their data (`TransferReceiptData`, `CardStatementData`,
  `UtilityBillData`).
- **Card number masking** (Q-DX2-11): new `Domain\Support\PanMasker`. Every Luhn-valid run of 13 to 19 digits
  (spaces or dashes allowed between digit groups, also when an expiry, CVV, amount or date follows) in any field of
  any document type keeps its last four digits only, before
  the data is stored, logged, exported, put in the query rows or handed to the next engine. Valid IBANs, decimals,
  dates and identifiers such as `INV-…` are left alone. Corrections are masked too, and rows written before 0.2 are
  masked when read.
- **Norma 43 files with several accounts** (0.2.0 slice S5, Q-DX2-6): the parser reads every account. The first
  account stays the uploaded document; each further account becomes a sibling extraction (`pending_review`, same
  tenant, uploader, source file and subjects) written in the same write unit as the first one's result, so a run that
  lost its lease adds none. New columns `document_extraction.split_group` (the first part's id) and `split_part`
  (1, 2, …) with the unique key `document_extraction_split` (tenant, split group, part). A re-upload of the same
  file points each part at the same part of the earlier upload. The source file is purged once no part needs it, an
  erasure of one part erases the whole group and a subject export covers every part. The review page links to the
  other accounts (`ui.show.split`); the API document carries `split_group` and `split_part`. `DocumentExtracted` gains
  `splitGroup`. New `ExtractionStoreInterface::splitGroup()`, `ExtractionQueries::siblings()`,
  `EngineCandidate::$siblings`, `ExtractionResult::$siblings`, `Settings::$splitAccounts` / `$maxAccounts`.
- Configuration `engines.norma43.split_accounts` (default `true`; `false` keeps the first account and adds the warning
  `ACCOUNTS_IGNORED`) and `engines.norma43.max_accounts` (1 to 200, default 20; more accounts fail the document with
  `too_many_accounts`). Configuration `export.include_address` (default `false`): the utility bill supply address is
  left out of CSV exports unless it is on (Q-DX2-12).
- **Fenced auto-approval** (0.2.0 slice S6, Q-DX2-7; off by default). New configuration section `auto_approval`
  (`enabled`, `tenants`, `document_types`, `engines` (default the bank-file parsers `norma43`, `camt053`, `ofx`,
  `csv_mapping`), `min_confidence` (0.90 to 1, default 0.98), `max_total`, `actor` (default `system:auto-approval`),
  `reopen_hours`). A document that reaches `pending_review` is approved without a person only when the switch, the
  tenant (new `AbstractTenantPolicy::autoApproval()`) and the type all allow it, its engine is listed, it has no issue
  of any severity, it is no duplicate, no party matched more than one host record, every part of a split file is
  clean, no amount is above `max_total` and its read confidence (new `AutoApproval::readConfidence()`, the mean
  confidence of the fields that hold a value) reaches the tenant's threshold. The approval is written in the same
  write unit as the `pending_review` result, as a conditional status change on that version, so a reviewer never acts
  on the pending version and a lost write leaves the document for a person. It is audited as `approve` with the new
  outcome `automatic` and the context `engine`, `confidence`, `document_confidence`; `DocumentApproved` gains
  `automatic`. A settings provider implementing the new `AutoApprovalSettingsInterface` answers the threshold per
  tenant (a failing provider: no auto-approval). New `Application\AutoApproval`, `Settings::autoApprovalMinConfidence()`.
- **Reopen an automatic approval** (Q-DX2-8) within `auto_approval.reopen_hours` (default 72, 0: never): new
  `ReviewService::reopen()`, API `POST /documents/{id}/reopen` (`If-Match`; 422 `DOCX_004` for a manual decision or a
  closed window), page action `POST {prefix}/{id}/reopen` (button on the review page, with a note naming the window).
  Access `approve`; audited as the new action `reopen` (allowed with `approved_version`, or denied `not_reopenable`);
  new event `DocumentReopened`. New columns `document_extraction.decided_automatically` and `reopen_until`; the API
  document carries `decided_automatically` and `reopen_until`. New `Extraction::isReopenable()`.
- **Card numbers masked at extraction are flagged**: the new warning `CARD_NUMBER_MASKED` names the first masked field,
  so a reviewer sees it and auto-approval never approves such a document.
- **HEIC / HEIF before OCR** (0.2.0 slice S7, Q-DX2-10; `engines.heic.enabled: false` by default). Uploads are taken
  in and converted to a private PNG copy by the external libheif programs (`heif-info` reads the size, `heif-convert`
  decodes the primary image), always under `prlimit` (address space `engines.heic.memory_limit`, CPU
  `engines.heic.cpu_seconds`, file size) with a wall-clock `engines.heic.timeout`, from an argument list, in a fresh
  private directory that is always removed. Nothing is decoded in PHP. The file is refused before decoding when it is
  larger than `engines.heic.max_bytes`, has no HEIF `ftyp` brand, or declares an image larger than
  `engines.tesseract.max_megapixels` or 32768 pixels a side; the output must be a PNG (magic bytes and `IHDR`) within
  the same caps. libheif older than `engines.heic.min_libheif` (default 1.22.0, the fixes of CVE-2026-32740 and CVE-2026-32741; the version is read from the `libheif` line of `heif-convert --version` only) is refused. Without a usable converter
  the document fails with `converter`, a refused image with `image_too_large` / `image_unreadable`, a failed run with
  `converter_failed`; a timeout retries. A host converter replaces it (`engines.heic.converter`, new
  `ImageConverterInterface`). `nowo:document-extract:engines` lists `heif-info` / `heif-convert` and the libheif
  version (`--check` fails below the minimum). New `Infrastructure\Engine\HeifConverter`.

### Changed

- HEIC / HEIF uploads are refused with `converter` only while `engines.heic.enabled` is off (as before by default).
- The review page shows HEIC sources as a download, not inline.
- `ConfiguredTenantPolicy` extends the new `AbstractTenantPolicy` and takes the auto-approval tenants as a second
  argument; `TenantPolicyInterface` documents `autoApproval()` as an optional method (unchanged signature).
- Card statement movements put the merchant in the movement query row's `description` column.
- `ExtractionStoreInterface::latestOfFile()` (the earlier upload of the same file) returns the first part of a split
  file only. Host stores must implement the new `splitGroup()` and keep the new `split_group` / `split_part` fields.

- The review page's *Extracted fields* table no longer lists the rows of editable lists (they are in their own tables);
  scalar corrections are unchanged.
- `ReviewService::correct()` now dispatches `DocumentCorrected` after the commit.
- A retried upload with the same idempotency key and another file, type or set of records is refused
  (`idempotency_conflict`) instead of returning the first extraction (see UPGRADING).
- The access checker and the guard are registered when the pages or the API are on (they were registered with the
  pages only).
- `nowo:document-extract:engines` describes `pdftoppm` as also needed by the local vision model engine.
- Dev requirement `nowo-tech/outbound-url-guard-bundle` ^1.6 (suggested for the local vision model engine).
- `ExtractionPipeline` takes the pixel cap (`engines.tesseract.max_megapixels`) as a new last constructor argument.
- New `Domain\Support\PngImage`: the PNG header checks shared by the libheif converter and the pipeline.

### Security

- `engines.heic.min_libheif` defaults to **1.22.0** (was 1.18.0): the fixes of CVE-2026-32740 (heap overflow in grid
  tiles, the normal layout of phone photos) and CVE-2026-32741 (mask images), after CVE-2025-68431 and CVE-2025-65586
  in 1.21.0. Distributions that backport fixes keep the older version number: `min_libheif: null` (or a lower
  version) is the host's own decision and risk. The gate does not cover the HEVC decoder (libde265); keep it updated
  (ZNT-M1).
- The libheif version is read only from the `libheif` line of `heif-convert --version`; any other number in the
  output is ignored and an unreadable version stays unknown (refused below a minimum) (ZNT-L1).
- The output of a host `ImageConverterInterface` is checked like the bundle's own (PNG signature, `IHDR`, pixel and
  byte caps) before any engine reads it; a refusal fails the document with `image_unreadable` / `image_too_large`
  (ZNT-I3).
- Local vision model engine: plain http is sent only when the address the guard checked (or the literal host) is
  private or loopback (classified by the guard's `PrivateNetworkTarget`, so IPv4-mapped, NAT64 and 6to4 IPv6 forms of
  a public IPv4 count as public, ZNT-v-L1) and is not a cloud metadata address; a public host over http is refused
  with `unsafe_url` even with `allow_http` and `allow_private` on (ZNT-L2). There is no separate connect timeout (not portable across HttpClient transports):
  `timeout` bounds an unreachable endpoint (documented, ZNT-I2).
- REST API: new `api.allowed_auth_schemes` (default `[Bearer]`). An `Authorization` header of any other scheme
  answers 401 before the guard, whatever the firewall decided: browsers attach Basic, Digest and Negotiate
  credentials to cross-site forms on their own, so the CSRF fence assumes Bearer-style credentials. The `http_basic`
  example is gone from API.md (ZNT-L3).
- Auto-approval: when any part of a split file is a duplicate of an earlier upload, no part is approved automatically
  (refusal `split_duplicate`); a re-uploaded file whose earlier upload was never split no longer slips parts 2..n
  through (ZNT-L4).
- Auto-approval: the container build logs a warning (container compiler log) when `auto_approval.engines` lists an
  engine that is not a bank-file parser; the read-confidence threshold is explained in CONFIGURATION, and the
  `min_confidence` help text says "read confidence (mean over filled fields)" (ZNT-I4).
- Card-number masking reads Unicode decimal digits (`\p{Nd}`: full-width, Arabic-Indic, Devanagari…) as ASCII digits
  and Unicode dashes between two digits (en and em dash, minus sign, non-breaking hyphen) as `-` before the scan
  (a dash after a word is kept, so `VISA–4111 1111 1111 1111` is masked too, ZNT-v-I1), so
  `4111–1111–1111–1111` and `４１１１…` are masked; a text with a masked card is stored in that ASCII form, any other
  text unchanged (ZNT-L5).
- REST API: `split_group` (the first part's id) is null when the viewer may not view the first part, like
  `duplicate_of` (ZNT-I6).
- Docs: the PHP and web-server request body limits for the API prefix (ZNT-I7); the post-commit audit entry and event
  of an auto-approval can be lost in a crash and how to reconcile (ZNT-I8); 0.1 rows are masked on read but not
  rewritten, a rewrite command is planned for 0.2.1 (ZNT-I1); the UPGRADING `split_group` column is `VARCHAR(36)` with
  the binary collation on MySQL / MariaDB, as mapped (ZNT-I5).

## [0.1.1] - 2026-12-16

### Changed

- **Upload form opens in a deferred modal** (REQ-UI-001 modals rule 8). The list page's *Upload a document* action is
  still a plain link to the upload page (no-JavaScript path and deep link) and now opens the form in UiKit's remote form
  dialog. The upload URL answers the full page or, for a dialog request (`X-Nowo-Dialog`), the form fragment
  (`_upload_fragment.html.twig`) through `RemoteDialogResponder`; both vary on the header. A refused submit re-renders in
  the dialog with `422`; a stored upload answers `204` + `X-Nowo-Redirect` to the review page (`303` on the full page).
  CSRF, access checks, upload validation and intake limits are unchanged. Needs UiKit 2.28 or later (the bundle already
  asked for 2.82). Demo: Playwright spec `modal.spec.ts`.

## [0.1.0] - 2026-12-16

First release (0.1.0, not tagged yet). Everything below ships together; there is no earlier version to upgrade from.

### Added

- **Security hardening before the first tag**: party search keys are HMAC-SHA256 with an env-only secret
  (`party_keys`, off by default, tenant-bound, `key_id` column and `previous` secrets for rotation); a row whose
  extracted data cannot be decrypted or decoded is refused (never read as empty); `PayloadCipherInterface` receives
  the extraction id to bind as associated data; CAMT.053 files with a document type declaration are declined after
  parsing too; the Claude SDK does not retry inside one budget reservation (`anthropic.max_retries` removed).
- **Doctrine mapping**: read-only PHP attribute mapping of the bundle tables (no XML mapping, no `doctrine.mapping`
  option), written through DBAL.

- **Pipeline.** Intake → engine cascade → normalisation → deterministic validation → human review → export, for three
  built-in document types: `receipt`, `invoice` (lines, tax breakdown, issuer and recipient) and `bank_statement`
  (account, period, balances, movements). Statuses `queued`, `deferred`, `processing`, `pending_review`, `approved`,
  `rejected`, `failed`.
- **Intake** (`IntakeService`, `nowo:document-extract:intake`): media type sniffed from the content (PDF, JPEG, PNG,
  WebP, GIF, TIFF, plain text, CSV, XML), size, page and subject caps per tenant, mandatory malware scan (clamd by
  default, fail closed) before the file is stored, private source store (filesystem by default, or a host
  `SourceFileStoreInterface`). An optional `idempotencyKey` (same tenant and uploader, 24 h) returns the first
  extraction to a retried upload (an expired key not swept yet is freed for the new upload); a same-file upload gets a new extraction marked `duplicateOf` (or reuses the
  uploader's own earlier one for the same records with `intake.reuse_duplicates`).
- **Engines** (`DocumentExtractorInterface`, tag `nowo_document_extract_kit.extractor`, autoconfigured;
  `AbstractDocumentExtractor` base class):
  - deterministic bank-file parsers: Norma 43 (AEB), CAMT.053, OFX and CSV with named column mappings;
  - PDF text layer through `pdftotext`;
  - local OCR through `pdftoppm` + `tesseract` (TSV output: the text is rebuilt from the words and the mean word
    confidence is published as the text confidence);
  - Claude (remote, opt-in) through the official `anthropic-ai/sdk` (^1.21), default model `claude-haiku-5-5`,
    structured output (`output_config.format` = the document type's JSON schema), stop reason checked before any
    content is read;
  - host engines with the same routing, opt-in and cap rules; `meteredByHost()` engines skip the bundle's budget
    guard. The text an engine reads is handed to the engines after it (a text-only engine runs on the OCR output).
- **Routing**: parsers first, then local OCR and remote engines by `routing.prefer` (default `local`); the cascade
  stops at the first candidate without validation errors at or above `accept_confidence` (per tenant, default 0.85).
- **Document types** (`DocumentTypeInterface`, tagged; `AbstractDocumentType`): JSON schema with `schema_version`,
  normalisation, CSV columns and validators. Hosts can register their own types.
- **Deterministic validation**: line totals, tax base × rate, tax total, NIF / CIF / NIE and IBAN check digits, date
  plausibility, opening balance + movements = closing balance. Issues carry a code and a severity; field confidence
  is a 0..1 value with three decimals (`DECIMAL(4,3)`), capped by the validation result.
- **Review UI** (`ui.enabled`, UiKit scaffolds + FormKit forms, 10 translations): list filtered by status, upload, review
  page with the source preview side by side, scalar corrections, approve / reject, link / unlink host records,
  JSON and CSV export links.
- **Export** (`ExportFormatterInterface`, `nowo:document-extract:export`): JSON with `format_version` and
  `schema_version`, CSV per table (`header`, `lines`, `taxes`, `movements`) with the tenant's delimiter, decimal
  separator and optional BOM; formula injection neutralised. Only approved data is exported, each row filtered by
  the access checker.
- **Subjects and parties**: up to `intake.max_subjects` (default 10, max 50) host records per document in a link
  table, searchable by any of them, versioned link / unlink. `PartyResolverInterface` returns up to five
  `PartyMatch` candidates with a reason (`tax_id_exact`, `iban_exact`, `email_exact`, `name_similar`); labels are never
  stored (`SubjectAccessInterface::label()` at view time; `null` hides the record). `Party` carries `email` and
  `country`. The resolver never creates or links anything.
- **Events** (after the commit, ids only, with `eventId`, `occurredAt` and `extractionVersion`): `DocumentExtracted`
  (also for `deferred`, with the reason and `retryAfter`), `DocumentApproved`, `DocumentRejected`,
  `DocumentErased`, and `ExtractionUsageRecorded` after each engine call (`usageId` UUID v7, attempt, engine, kind,
  model, pages, tokens, cost in micros + ISO 4217 currency + `costEstimated`, latency, failure reason, `hostMetered`).
- **Read port** `ExtractionReaderInterface::approved(TenantId, DocumentId)` returning a typed `ApprovedDocument`.
- **Messenger** (`messenger.enabled`): `ProcessExtraction` message carrying the document id only, retry delay
  through `DelayStamp`, optional transport name; without Messenger the document is processed in the uploading
  request.
- **Budget guard** `ExtractionBudgetGuardInterface` (the request carries tenant, document, actor, subjects, engine, kind, the engine's `model()`, pages and estimated tokens): `reserve(BudgetRequest)` → `BudgetDecision` (granted, reason,
  `retryAfter`, `reservationId`), `settle()` and `release()`. Default DBAL guard: remote calls and pages per tenant
  and UTC day. A denial (or an engine's `EngineBudgetExceededException`) defers the document until `retryAfter`
  without spending an attempt; when a local result already exists the document goes to review and keeps the reason
  (`remoteSkipped`, `remoteRetryAfter`), shown as a neutral note on the review page and audited as `remote_call`
  denied. The processing claim is renewed atomically before every remote (paid) call: a run whose lease expired and
  whose document was claimed again stops before the call.
- **Maintenance** (`nowo:document-extract:maintain`): purge source files and extracted data past retention (a
  tombstone row stays), re-queue waiting documents, due budget deferrals and expired processing leases, forget
  day-old idempotency keys. A document nobody reviews within `retention.pending_days` (per tenant, default 180) has
  its source and data purged and ends `failed` (`review_expired`).
- **GDPR** (`PersonalData`, `nowo:document-extract:personal-data`): export / erase by actor, by host record
  (subject), search by party key (tax id, IBAN or e-mail), erase one document or a whole tenant. Erasures run in
  bounded batches until nothing matches (lost version races retried, `ErasureResult` with what remains); actor
  erasure is per tenant (`--all-tenants` in the console) and audited per document; unlinking or erasing a record
  also drops it from the party candidates.
- **Audit**: `DocumentExtractAuditSinkInterface` with a PSR-3 log sink and an AuditKit bridge (used automatically
  when the recorder exists): uploads (allowed / refused with reason), source views, corrections (field names only),
  approve, reject, link, unlink, exports (count, format), erasures, remote calls (allowed / denied with reason).
- **Settings**: `DocumentExtractKitConfigProviderInterface` answering per tenant; default from the configuration,
  optional runtime-setting bridge (database or env per setting, encrypted API key); `SettingsCatalog::settings()` and
  `nowo:document-extract:settings` list every setting with its default, secrecy and env-only flag.
- **Tenancy**: opaque `TenantId`; `tenant.required` (on when a resolver is set) refuses work without a tenant
  instead of using `tenant.default`; console commands take `--tenant`.
- **Access**: `AccessCheckerInterface::can(actor, tenant, action, ?document)` with the actions `view`, `upload`,
  `review`, `approve`, `link`, `erase`, `export`; default role checker (`security.access_roles`,
  `security.review_roles`); `SubjectAccessInterface::canLink()` at intake, on link and on unlink (403 + audit). The
  review page links a duplicate's earlier upload only when the viewer may view it; exports need `view` and `export`
  on each document.
- **Payload encryption** (optional `PayloadCipherInterface`, `storage.payload_cipher`) of the extracted data at rest.
- **Commands**: `nowo:document-extract:{intake,process,maintain,engines,settings,export,personal-data}`.
- **Error codes**: `DOCX_001` intake refused (reasons `type`, `size`, `pages`, `empty`, `infected`, `scan_failed`,
  `document_type`, `storage`, `converter`, `subject`, `idempotency_key`), `DOCX_002` not found, `DOCX_003` stale
  review (409, reload), `DOCX_004` invalid review data, `DOCX_005` engine failed, `DOCX_006` engine declined,
  `DOCX_007` export refused, `DOCX_008` access denied, `DOCX_009` remote budget exceeded; `CONFLICT_001` /
  `CONFLICT_002` (409) on lasting lock conflicts.
- **Quality**: PHPStan level max with the FrankenPHP rulesets, 100 % coverage of `src/`, Deptrac layers, Rector,
  Igor worker audit (baseline with reasons), database suite on SQLite, MySQL 8.4, MariaDB 11.4 and PostgreSQL 17,
  FrankenPHP worker-mode tests.

### Security

- Remote engines are off by default: an env-only kill switch (`remote.enabled`), a per-tenant opt-in, a page cap per
  call and a budget reservation all have to allow a call. No URL from a document or a user is ever fetched.
- The document sent to Claude is treated as untrusted (system prompt), the answer can only be JSON of the type's
  schema, it is normalised and validated deterministically, it never triggers an action, and a person approves it.
- Mandatory malware scan before storage; source files outside the web root; preview served with a restrictive
  Content-Security-Policy, `nosniff`, `no-store` and `no-referrer`; CSRF on every form (checked at build time).
- Logs, exceptions, events and audit entries carry ids, codes and counts only, never document content.
- PDF pages are counted by `pdfinfo` (`engines.pdf_info`), pages inside compressed object streams included; a PDF
  whose pages cannot be counted is refused at intake (`pdf_unreadable`; `pdf_inspector_missing` when `pdfinfo` is not
  installed). An answer with more than one `Pages:` line (a Title or other Info string holding a newline and a forged
  count) is an unknown count, never trusted by position. The count drives `intake.max_pages`, `remote.max_pages`, the
  daily page cap and the token estimate. `nowo:document-extract:engines --check` fails when `pdfinfo`, `pdftotext`,
  `pdftoppm`, `tesseract` or (with a memory limit or remote engines on) `prlimit` is missing; without `prlimit` every run logs a warning.
- A remote engine receives the PDF rebuilt page by page from the counted pages (`engines.pdf_pages`: `pdfseparate` +
  `pdfunite`), never the original, so a page tree claiming fewer pages than it holds cannot send more pages than were
  counted, capped and paid for. The copy must hold exactly the counted page objects under one page tree and stay
  within the smaller of `engines.pdf_pages.max_bytes` and `intake.max_bytes`, bounded while it is written (`prlimit
  --fsize`, running total per page; prlimit is needed while remote engines are on); otherwise
  no remote engine runs (`remote_call` denied `pdf_copy`, `remote_skipped` = `pdf_copy`). A copy that timed out is
  retried like an unavailable engine; a tool killed by a signal refuses the file (the runner reports 128 + signal). The processing lease check adds twice `pdf_pages.timeout` when the Claude
  engine is on. `CommandRunnerInterface::run()` takes an optional file size cap.
- Scratch files are removed even after a fatal error (shutdown cleanup of the live private directories) and each run
  first sweeps its own private directories (owner and 0700 checked) older than twice `routing.processing_lease`
  (`ScratchFilesInterface::sweep()`).
- Maintenance and erasure read and write metadata only: a row whose extracted data cannot be decrypted never stops a
  run, and is still purged, re-queued, unlinked or erased (its party candidates are dropped unread). Erasing a host
  record also removes it from the party candidates of every document of the tenant; erasing the placeholder actor
  `erased` does nothing; an erased uploader's retry key is cleared with the id.
- Party-key secrets (current and previous) shorter than 32 bytes fail the container build (literal values) or the
  first construction of the store (env values), never the first write; each secret is checked on its own, and a
  `previous` entry reusing the current `key_id` is refused. Metadata reads select the metadata columns only.
- A host budget guard's reason is stored as a bounded code (`remote_skipped` is 64 characters; free text or longer
  codes become `host_budget`); the budget reservation is released on any failure of the claim renewal.
- The duplicate notice on the review page appears only to a viewer who may view the earlier upload; anyone else sees
  no notice, so it never reveals that someone else uploaded the same file.
- OCR pixel limits: images above `engines.tesseract.max_megapixels` (default 40) are refused from their header, PDF
  pages render at `engines.tesseract.dpi` (default 300) lowered to that pixel budget (refused below 72 dpi), and every
  external program runs under `prlimit --as=engines.memory_limit` (default 1 GiB) when `prlimit` is installed.
- Scratch files: a fresh 0700 directory per engine call and per source copy (by default directly in the system
  temporary directory, no shared predictable path), files created exclusively with mode 0600 before writing; a
  configured `engines.work_dir` must be owned by the process user and closed to group and others.
- Per-document access checks on every page, download, export row and duplicate reuse; another tenant's document
  answers 404.

See [SECURITY.md](SECURITY.md) and [PRIVACY.md](PRIVACY.md).

### Known limitations

- The review list is paged before the per-document `View` check of a host access checker: a page may show fewer rows
  than `ui.per_page`. Hosts that restrict visibility per document should also scope the list (tenant, subject filter).
- Party search keys are unsalted SHA-256 hashes of the normalised tax id / IBAN / e-mail (pseudonymous, not anonymous)
  and are written even with a payload cipher.
- Receipt taxes are in the JSON export only (the receipt CSV has `header` and `lines`).
- HEIC / HEIF uploads are refused (`DOCX_001` reason `converter`): convert to JPEG or PDF first.
- OCR uses `pdftoppm` + `tesseract` (not `ocrmypdf`).
- Only the first account of a Norma 43 file is read.
- `findIban` needs a separator (space, line end or punctuation) after the IBAN in free text.
- Cost is `null` / estimated unless the engine reports it (the Claude engine reports tokens; a host engine may report
  the real cost).
- The review UI corrects scalar fields only; lines and movements are fixed by re-extraction.
- A stale review answers `DOCX_003` (409), not `CONFLICT_00x`.
- StorageKit is not a bridge: alias `storage.service` to a store of your own over it.
- The runtime-setting bridge serves instance-wide values; per-tenant values come from your own
  `settings_provider`.
- No DoctrineEncrypt bridge: alias `storage.payload_cipher` to a cipher of your own. With a cipher the line and
  movement query tables are not written.
- Source and data retention dates are fixed when the document is decided or fails; changing a retention setting is
  not retroactive.
- Engines read the source from a private scratch copy.
- The default DBAL budget guard counts calls and pages: its `settle()` is a no-op.
- Budget deferrals are re-queued by the maintenance command after `retryAfter` (schedule it).
- The `DocumentExtractUsage` entity has a date in its id that the ORM cannot hydrate: read it with DBAL or DQL
  scalar queries.
- With `security.allow_unauthenticated` and no SecurityBundle, set `security.access_checker` (for example `allow_all`,
  demos only).
- REST API, local vision LLM and auto-approval come in 0.2 ([ROADMAP.md](ROADMAP.md)).
