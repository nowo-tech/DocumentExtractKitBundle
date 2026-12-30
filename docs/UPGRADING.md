# Upgrading

## Table of contents

- [To 0.2.2](#to-022)
- [To 0.2.1](#to-021)
  - [Database schema: three-way match](#database-schema-three-way-match)
  - [Purchase orders, delivery notes and the three-way match (opt-in)](#purchase-orders-delivery-notes-and-the-three-way-match-opt-in)
  - [Auto-approval: material fields](#auto-approval-material-fields)
  - [Card numbers stored by 0.1](#card-numbers-stored-by-01)
- [To 0.2.0](#to-020)
  - [Database schema: `request_fingerprint`](#database-schema-request_fingerprint)
  - [REST API (opt-in)](#rest-api-opt-in)
  - [Local vision model engine (opt-in)](#local-vision-model-engine-opt-in)
  - [Row corrections](#row-corrections)
  - [Database schema: split Norma 43 files](#database-schema-split-norma-43-files)
  - [New document types and card number masking](#new-document-types-and-card-number-masking)
  - [Database schema: automatic approvals](#database-schema-automatic-approvals)
  - [Auto-approval (opt-in)](#auto-approval-opt-in)
  - [HEIC / HEIF conversion (opt-in)](#heic--heif-conversion-opt-in)
- [To 0.1.1](#to-011)
- [To 0.1.0 (first install)](#to-010-first-install)
  - [Requirements](#requirements)
  - [Database schema](#database-schema)
  - [Minimum configuration](#minimum-configuration)
  - [Multi-tenant hosts](#multi-tenant-hosts)
  - [Scheduling and Messenger](#scheduling-and-messenger)
  - [Enabling remote engines safely](#enabling-remote-engines-safely)
  - [Known limitations to plan for](#known-limitations-to-plan-for)

## To 0.2.2

No schema or code change is needed. Only hosts with a remote engine on (`engines.anthropic.enabled`
or `engines.openai_compatible.enabled`) are affected:

- **Calls cut by a timeout now count towards the daily cap** (`remote.daily_calls`, `remote.daily_pages`), and so do
  calls whose connection was lost after it was made. Each attempt of a document is one call. If your provider or your
  own server is slow or unstable the cap is reached sooner: raise `timeout` first, then the cap if it is too tight. A
  budget guard of your own gets `settle()` instead of `release()` for these calls.
- The Claude engine fails on a redirect (`redirect`). If `engines.anthropic.base_url` points at a gateway that redirects,
  set the final address.
- `base_url` of both engines may be `%env(…)%`. A value that is not allowed leaves the engine unavailable at run time
  instead of failing the build: check it with `nowo:document-extract:engines`.
- A generation is no longer cut after `engines.anthropic.connect_timeout` (10 s by default). If you raised that option
  to work around the cut, you can remove it.
- `engines.anthropic.connect_timeout` is still accepted (1..60) but has no effect. `engines.anthropic.timeout` (default
  120 s) is the only limit: it bounds the whole call, connection included. An API address that drops packets now holds
  the worker for up to `timeout` per attempt instead of `connect_timeout`; lower `timeout` if that is too long.
- `routing.processing_lease` needs no change: its build check already counted `engines.anthropic.timeout`.

## To 0.2.1

### Database schema: three-way match

Two new tables (S8): the order key of each invoice, purchase order and delivery note, and the proposals linking them.
The bundle deletes their rows when a document is erased or its data is purged, so **the migration is mandatory and
must run before 0.2.1 is deployed, even if you leave the three-way match off**: without the tables every erasure
(GDPR) and every data purge fails. Generate the migration with `doctrine:migrations:diff`, or write it
by hand (default prefix `nowo_`; MySQL / MariaDB shown):

```php
public function up(Schema $schema): void
{
    $this->addSql('CREATE TABLE nowo_document_extraction_order_key (extraction_id VARCHAR(36) NOT NULL, tenant VARCHAR(128) NOT NULL, document_type VARCHAR(32) NOT NULL, order_key VARCHAR(64) NOT NULL, INDEX nowo_document_extraction_order_lookup (tenant, order_key), PRIMARY KEY (extraction_id))');
    $this->addSql('CREATE TABLE nowo_document_extraction_match (extraction_id VARCHAR(36) NOT NULL, related_id VARCHAR(36) NOT NULL, tenant VARCHAR(128) NOT NULL, extraction_type VARCHAR(32) NOT NULL, related_type VARCHAR(32) NOT NULL, decision VARCHAR(16) NOT NULL, result LONGTEXT NOT NULL, decided_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX nowo_document_extraction_match_tenant (tenant, extraction_id), INDEX nowo_document_extraction_match_related (tenant, related_id), PRIMARY KEY (extraction_id, related_id))');
}

public function down(Schema $schema): void
{
    $this->addSql('DROP TABLE nowo_document_extraction_match');
    $this->addSql('DROP TABLE nowo_document_extraction_order_key');
}
```

- **MySQL and MariaDB.** Every `VARCHAR` column of both tables is an exact column: add
  `CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin` (MySQL) or `COLLATE utf8mb4_nopad_bin` (MariaDB) to each of them,
  as for the other identifiers (INSTALLATION, "Supported databases"), or `doctrine:migrations:diff` shows drift
  afterwards. The entity maps `string(36)` for the ids: `VARCHAR(36)`, not `CHAR(36)`.
- **PostgreSQL.** `result TEXT`, the dates `TIMESTAMP(0) WITHOUT TIME ZONE`, and the indexes as separate statements:
  `CREATE INDEX nowo_document_extraction_order_lookup ON nowo_document_extraction_order_key (tenant, order_key)`,
  `CREATE INDEX nowo_document_extraction_match_tenant ON nowo_document_extraction_match (tenant, extraction_id)`,
  `CREATE INDEX nowo_document_extraction_match_related ON nowo_document_extraction_match (tenant, related_id)`.
- **SQLite.** `result CLOB`, `DATETIME` dates, separate `CREATE INDEX` statements as on PostgreSQL.

### Purchase orders, delivery notes and the three-way match (opt-in)

- Two new built-in types: `purchase_order` and `delivery_note`. A host type registered with one of these names now
  clashes with the built-in one: rename it before upgrading.
- **Invoices gain `order_number`** (the purchase order the invoice answers; schema version stays 1, the field is
  additive). The invoice CSV `header` table gains an `order_number` column **at the end**: a consumer that reads
  columns by position keeps working, one that rejects unknown columns must accept it. Stored invoices read it as
  `null`.
- **The three-way match is off** unless `three_way_match.enabled` is true. When on, each invoice, purchase order and
  delivery note pending review or approved gets an order key, and documents of the same tenant, order number and
  supplier are proposed to each other with their line issues (codes and line positions only). A reviewer confirms or
  rejects each proposal on the review page or through `POST /documents/{id}/matches/{related}/{decision}`: nothing is
  approved, changed or linked to host records. Only documents written after it is turned on are matched; documents
  already pending or approved join their group the next time they are written (a correction, a decision).
- **Turning it on needs `three_way_match.key_secret`**: an env-only secret of at least 32 bytes
  (`%env(DOCUMENT_EXTRACT_ORDER_KEY_SECRET)%`); the container build fails without it. The stored order keys are an
  HMAC under it, so a database reader cannot recover purchase order numbers by guessing. Changing the secret splits
  existing groups until their documents are written again.
- **Bounds.** `three_way_match.max_group` now accepts 2..50 (default 20); the new `three_way_match.max_lines`
  (1..500, default 200) is the most lines of a document compared line by line: a pair with a longer document gets the
  single issue `too_many_lines`, and such a delivery note counts as nothing delivered.
- **What a proposal means.** Its issues sum the deliveries of the whole group, including delivery notes the viewer may
  not open; a decision applies to the pair, needs `review` on the document answered and `view` on the other one, and
  does not raise the version (two reviewers deciding the same pair: the later one wins). Match issues do not stop an
  automatic approval: keep invoices out of `auto_approval.document_types` if a `price_mismatch` must stop one. See
  SECURITY "Three-way match" and CONCURRENCY.
- **Host extraction stores** (a custom `ExtractionStoreInterface`) need nothing new; the proposals live in the new
  `ThreeWayMatchStoreInterface` (DBAL by default). A host that erases rows itself must also delete the rows of these
  two tables.

### Auto-approval: material fields

Owner decision B (0.2.1): each built-in type names its material fields (amounts, dates, IBAN, counterparty;
`AbstractDocumentType::autoApprovalFields()`), and an empty material field counts as 0 in the read confidence the
auto-approval compares with `auto_approval.min_confidence`. On top of that, a document with any material field empty
is never approved automatically, whatever its read confidence (refusal `material_missing`): every scalar material
field must hold a value and every row of a list each material field of its rows (a list with no rows is left to the
type's validation). Bank files that carry their account, currency and balances, the default case, are not affected.
A host that reads `AutoApproval::refusal()` reasons gets the new code `material_missing`.

- **Host types** name none by default (`[]`, as in 0.2.0): override `autoApprovalFields()` to opt in.
- **The build warning** for engines that are not bank-file parsers in `auto_approval.engines` is now logged only when
  `auto_approval.document_types` lists a host type: the built-in types are covered by their material fields, a host
  type cannot be inspected when the container is built.

### Card numbers stored by 0.1

Rows written by 0.1 keep full card numbers in the stored JSON and in the line / movement query rows (0.2.0 masks
them on read). Rewrite them once with the new command, which is safe while the application runs:

```bash
php bin/console nowo:document-extract:mask-cards --dry-run   # count only
php bin/console nowo:document-extract:mask-cards             # batches of 200; -v prints the last id of each batch
php bin/console nowo:document-extract:mask-cards --after=<id> --max-batches=50   # resume, bounded
```

Each row is rewritten only if it is still at the version read, and its version is not raised (readers already saw
it masked). A row changed meanwhile is skipped: the application wrote it masked. A second run changes nothing. With a
payload cipher the payload is encrypted again with the same cipher; rows whose data cannot be read are counted and
left alone. The line and movement texts are rebuilt from the masked payload (cut at 500 / 64 characters as the store
writes them), so a card number that 0.1 cut at that limit, whose remaining digits no longer pass the Luhn check, is
masked too. A batch holds up to `--batch` full payloads in memory (statements of thousands of movements are large):
keep the default 200, or lower it for such files. Back up the extraction tables first, as for any data rewrite.

## To 0.2.0

### Database schema: `request_fingerprint`

One new nullable column on the extraction table (the REST API idempotency check, Q-DX2-3). Generate the migration as
usual:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

or write it by hand (default prefix `nowo_`; the same statement on MySQL, MariaDB, PostgreSQL and SQLite):

```php
// migrations/Version20261220000000.php
public function up(Schema $schema): void
{
    $this->addSql('ALTER TABLE nowo_document_extraction ADD request_fingerprint CHAR(64) DEFAULT NULL');
}

public function down(Schema $schema): void
{
    $this->addSql('ALTER TABLE nowo_document_extraction DROP request_fingerprint');
}
```

Rows of 0.1 keep `NULL` and compare a retried upload by its idempotency key only, as before. New uploads with a key
store the SHA-256 of (file SHA-256, type, sorted records); a retry with the same key and **another** file, type or set
of records is now refused with the intake reason `idempotency_conflict` (`409` in the API, a form error on the upload
page) instead of returning the first extraction. The maintenance sweep clears the fingerprint with the key.

### REST API (opt-in)

Nothing changes until you set `api.enabled: true` and import the routes with `type: nowo_document_extract_kit_api`
(see [API.md](API.md)). Then:

- Put the API prefix (`%nowo_document_extract_kit.api_prefix%`, default `/api/document-extract/v1`) behind a
  **stateless** firewall with your token authenticator and an `access_control` rule; do not allow credentialed CORS
  on it. The routes are `_stateless`: a stateful firewall on the prefix makes the framework report session use.
- Use a **Bearer-style** authenticator (API tokens, OAuth access tokens). `api.allowed_auth_schemes` (default
  `[Bearer]`) answers 401 to any other `Authorization` scheme: an HTTP Basic, Digest or Negotiate firewall on the
  prefix gets 401 for every request, because browsers send those credentials on cross-site forms by themselves. A
  custom token scheme (`ApiKey`, `Token`) can be added to the list.
- `ExtractionStoreInterface` gained `searchAfter()` (keyset list). The bundle's DBAL store implements it; a host that
  replaced the store with its own class must add it.
- `IntakeService::submit()` returns an `IntakeOutcome` (extraction + whether this request stored it); `intake()` is
  unchanged.

### Local vision model engine (opt-in)

Nothing changes until you set `engines.openai_compatible.enabled: true` (see
[CONFIGURATION.md](CONFIGURATION.md#local-vision-model-engine)). Then:

- `composer require symfony/http-client nowo-tech/outbound-url-guard-bundle` (^1.6). Registering the guard bundle is
  not needed: the engine builds its own guard instance.
- Set `base_url` (env-only), a `model` (or the runtime setting `openai_compatible_model`) and, when the endpoint
  needs one, `api_key` as an `%env(…)%` placeholder or the runtime setting `openai_compatible_api_key`. A server on
  your own network needs `allow_private: true`; plain http also needs `allow_http: true`, and is used only when the
  host resolves to a private or loopback address.
- It is a remote engine: it runs only with `remote.enabled`, the tenant opted in and `remote.max_pages`; set
  `count_in_budget: false` for a free model, or raise `remote.daily_calls` / `daily_pages`.
- `routing.processing_lease` must cover its `timeout` plus a page render (the build says so if it does not).
- A host `settings_provider` keeps working unchanged; implement `OpenAiCompatibleSettingsInterface` on it to answer
  the model and key per tenant.
- Host code that builds `Settings` or `ConfiguredConfigProvider` itself: both gained optional last constructor
  arguments (no change needed).

### Row corrections

No configuration key and no schema change for the row corrections (the `line` and `movement` tables are rewritten with
every version, as in 0.1). Check, if you extend the bundle or override its pages:

- **Host document types** that extend `AbstractDocumentType` keep working: `editableCollections()` returns `[]`, so no
  row list is editable. To open one, return `collection => max rows` and list the row fields as `<collection>.*.<field>`
  in `editableFields()` (for example `['items' => 200]` and `items.*.amount`). Types that implement
  `DocumentTypeInterface` directly have no row lists (the interface is unchanged).
- **New event** `DocumentCorrected` after every correction (also header-only corrections through `correct()`). A
  listener that treats unknown events as errors must accept it.
- **Template overrides** of `@NowoDocumentExtractKitBundle/show.html.twig` must print the `row_tables` and the
  `remote_form_dialog` shell for `row_dialog` (see the bundle's template), or rows are no longer shown: the
  *Extracted fields* table now leaves out the rows of editable lists.
- **Routes**: three new routes under the prefix (`/{id}/rows/{collection}/add`, `/{id}/rows/{collection}/{index}/edit`,
  `/{id}/rows/{collection}/{index}/remove`, `GET` and `POST`); a firewall or `access_control` rule on the prefix covers
  them. They vary on `X-Nowo-Dialog` like the upload page.
- **Audit**: row corrections are `correct` entries with the context `collection`, `rows_added`, `rows_removed`,
  `rows_changed` (header corrections keep `fields`).

### Database schema: split Norma 43 files

Two new nullable columns and one unique key on the extraction table (one extraction per account of a Norma 43 file,
Q-DX2-6). Generate the migration with `doctrine:migrations:diff`, or write it by hand (default prefix `nowo_`):

```php
public function up(Schema $schema): void
{
    // MySQL: VARCHAR(36) CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_bin` DEFAULT NULL; MariaDB: COLLATE `utf8mb4_nopad_bin`
    $this->addSql('ALTER TABLE nowo_document_extraction ADD split_group VARCHAR(36) DEFAULT NULL');
    $this->addSql('ALTER TABLE nowo_document_extraction ADD split_part SMALLINT DEFAULT NULL');
    $this->addSql('CREATE UNIQUE INDEX document_extraction_split ON nowo_document_extraction (tenant, split_group, split_part)');
}

public function down(Schema $schema): void
{
    $this->addSql('DROP INDEX document_extraction_split ON nowo_document_extraction'); // PostgreSQL / SQLite: DROP INDEX document_extraction_split
    $this->addSql('ALTER TABLE nowo_document_extraction DROP split_part');
    $this->addSql('ALTER TABLE nowo_document_extraction DROP split_group');
}
```

`split_group` is a `VARCHAR(36)` like the other id columns (the entity maps `string(36)`), and on MySQL and MariaDB
it is an exact column with the binary collation of the other identifiers (INSTALLATION, "Supported databases"), so
`doctrine:migrations:diff` shows no drift afterwards.

Rows of 0.1 keep `NULL` in both (one extraction per file, as before). From 0.2 a Norma 43 file with several accounts
gives one extraction per account: the first keeps the uploaded document's id, the others are new `pending_review`
extractions of the same tenant, uploader and source file. Check:

- **Listeners of `DocumentExtracted`** receive one event per account; `splitGroup` (new, nullable) names the group.
- **Hosts that count documents per upload** see more than one extraction for such a file. Set
  `engines.norma43.split_accounts: false` to keep only the first account (warning `ACCOUNTS_IGNORED`).
- `engines.norma43.max_accounts` (default 20, 1 to 200): a file with more accounts fails with `too_many_accounts`.
- **Erasure** of one part erases every part of the file (they share the source file); a subject export covers them.
- **Host extraction stores** (a custom `ExtractionStoreInterface`) must implement `splitGroup()`, keep the
  `splitGroup` / `splitPart` fields, and return only the first part from `latestOfFile()`.

### New document types and card number masking

- Three new built-in types: `transfer_receipt`, `card_statement` and `utility_bill`. A host type registered with one
  of these names now clashes with the built-in one: rename it before upgrading.
- **Card numbers are masked** in every document type (Q-DX2-11): a Luhn-valid run of 13 to 19 digits keeps its last
  four digits only, in stored data, query rows, exports, logs and corrections. Rows written by 0.1 are masked when
  read; no data migration is needed, but the stored JSON and the line / movement query rows of old rows keep the
  digits until the row is next written (masked on read, not rewritten; 0.2.1 adds the rewrite command
  `nowo:document-extract:mask-cards`, see [To 0.2.1](#card-numbers-stored-by-01)). A host that needs full card numbers must not read them from this bundle. Unicode digits (full-width,
  Arabic-Indic…) and Unicode dashes between digits are read as ASCII before masking.
- **Utility bill supply address** is left out of CSV exports by default (Q-DX2-12). Set `export.include_address: true`
  to export it. JSON exports and the review page always show it.

### Database schema: automatic approvals

Two new columns on the extraction table (Q-DX2-8). Generate the migration with `doctrine:migrations:diff`, or write it
by hand (default prefix `nowo_`):

```php
public function up(Schema $schema): void
{
    $this->addSql('ALTER TABLE nowo_document_extraction ADD decided_automatically BOOLEAN DEFAULT false NOT NULL');
    $this->addSql('ALTER TABLE nowo_document_extraction ADD reopen_until DATETIME DEFAULT NULL'); // PostgreSQL: TIMESTAMP(0) WITHOUT TIME ZONE
}

public function down(Schema $schema): void
{
    $this->addSql('ALTER TABLE nowo_document_extraction DROP reopen_until');
    $this->addSql('ALTER TABLE nowo_document_extraction DROP decided_automatically');
}
```

Existing rows keep `false` / `NULL`: every earlier decision stays a person's decision.

### Auto-approval (opt-in)

Off unless `auto_approval.enabled` is true, the tenant opted in and the document type is listed (Q-DX2-7). Before you
turn it on:

- **Tenant policy.** The default policy approves for the tenants in `auto_approval.tenants`. A host `tenant_policy`
  service decides through `autoApproval(TenantId $tenant, string $type): bool`: extend the new
  `AbstractTenantPolicy` (it answers `false`) and override it. A policy that implements `TenantPolicyInterface`
  directly and has no such method never auto-approves.
- **Threshold.** `auto_approval.min_confidence` (0.90 to 1, default 0.98) is compared with the read confidence, the
  mean confidence of the fields that hold a value (empty optional fields are left out; the stored document confidence
  still counts them as 0). A `settings_provider` that implements `AutoApprovalSettingsInterface` answers it per tenant.
- **Engines.** Only the bank-file parsers by default. List OCR or model engines in `auto_approval.engines` only if
  you accept their error rate without review; the container build logs a warning for them.
- **Split files.** When any part of a split Norma 43 file is a duplicate of an earlier upload, no part of it is
  approved automatically (`split_duplicate`).
- **Audit and event after the commit.** The `approve` / `automatic` audit entry and `DocumentApproved` follow the
  commit and are lost if the process dies in between (see CONCURRENCY): reconcile on `decided_automatically` if you
  must not miss one.
- **Ceiling.** `auto_approval.max_total` (a decimal string) keeps large documents for a person.
- **Listeners of `DocumentApproved`** see the new `automatic` flag; the reviewer is `auto_approval.actor`. A reopened
  approval dispatches the new `DocumentReopened`: a host that booked an automatic approval must undo or hold it.
- **Host extraction stores** must keep the new `decidedAutomatically` / `reopenUntil` fields.
- The new warning `CARD_NUMBER_MASKED` appears on documents whose text held a card number; hosts that count warnings
  will see it.

### HEIC / HEIF conversion (opt-in)

`engines.heic.enabled: true` needs `heif-info`, `heif-convert` (Debian/Ubuntu `libheif-examples`, Alpine
`libheif-tools`) and `prlimit`, or a converter service of the host (`engines.heic.converter`). Run
`nowo:document-extract:engines --check` after the install. `engines.heic.min_libheif` defaults to 1.22.0 (the fixes of
CVE-2026-32740 and CVE-2026-32741; see CONFIGURATION): a distribution that backports security fixes to an older version
(Ubuntu 24.04 ships 1.17, Debian 12 ships 1.15) must set it to `null` consciously, after checking its advisories and at
its own risk, or the converter stays unavailable and HEIC uploads fail with `converter`. Keep the HEVC decoder
(libde265) updated as well: the version gate does not cover it.

## To 0.1.1

No configuration, schema or public API change. With `ui.enabled`, the list page now opens the upload form in a deferred
modal ([USAGE](USAGE.md#upload-in-a-deferred-modal-011)); the upload page itself, its URL, route name and full-page
answer stay (it is the no-JavaScript path and the deep link). Check, if you override templates or test the pages:

- A host override of `@NowoDocumentExtractKitBundle/index.html.twig` must keep printing the `remote_form_dialog` shell
  for the `upload_dialog` variable (see the bundle's `nowo_ui_list_after` block), or the action falls back to the plain
  link and opens the full page.
- The upload URL varies on `X-Nowo-Dialog` (`Vary` header) and answers `204` + `X-Nowo-Redirect` instead of `303` to a
  request that sends it; a cache in front of the app must honour `Vary`.
- The page script `js/nowo-ui-dialog.js` of UiKit must be loaded (it is in UiKit's default `scripts` list).

## To 0.1.0 (first install)

0.1.0 is the first release: there is nothing to migrate from. These are the steps and decisions of a first install.
Full option reference: [CONFIGURATION.md](CONFIGURATION.md); installation steps: [INSTALLATION.md](INSTALLATION.md).

### Requirements

- PHP `>=8.2 <8.7`, Symfony `^7.4 || ^8.0`, Doctrine ORM 3 and DBAL 3.8+ or 4.
- `pdfinfo` (poppler-utils) to take PDFs in (page count; without it PDF uploads are refused), and `prlimit`
  (util-linux) for the memory cap of the external programs (skipped without it).
- For local engines: `pdftotext` and `pdftoppm` (poppler-utils) and `tesseract` with the language packs you set in
  `engines.tesseract.languages` (default `spa+eng`). `nowo:document-extract:engines` shows which engines are
  available.
- A clamd socket (`scanner.clamd.dsn`, env-only) or your own `MalwareScannerInterface` (`scanner.service`). The scan
  is mandatory: without a clean verdict every upload is refused (`DOCX_001` reason `scan_failed`).
- For the review pages (`ui.enabled`): SecurityBundle, Twig, `symfony/form`, `symfony/validator`,
  `symfony/security-csrf` (CSRF must be on; the container build fails otherwise), UiKit and FormKit.

### Database schema

The bundle maps six tables on the configured entity manager (`doctrine.entity_manager`, default the host's), with the
prefix `doctrine.table_prefix` (default `nowo_`): `document_extraction`, `document_extraction_subject`,
`document_extraction_party_key`, `document_extraction_line`, `document_extraction_movement` and
`document_extract_usage`. The mapping is read-only (the bundle writes through DBAL). Create the tables with your usual
migration flow:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

Choose `doctrine.table_prefix` before the first migration; changing it later means renaming the tables yourself.

### Minimum configuration

```yaml
# config/packages/nowo_document_extract_kit.yaml
nowo_document_extract_kit:
    scanner:
        clamd:
            dsn: '%env(DOCUMENT_EXTRACT_CLAMD_DSN)%'
    storage:
        directory: '%kernel.project_dir%/var/document-extract'   # private, outside the web root
    ui:
        enabled: true
```

Remote engines stay off; parsers and local engines work as soon as their binaries exist.

### Multi-tenant hosts

- Alias `tenant.resolver` to your `TenantResolverInterface`. `tenant.required` is then on by default: a request or a
  message without a tenant is refused instead of falling back to `tenant.default`, and console commands need
  `--tenant`.
- Alias `security.access_checker` to your own `AccessCheckerInterface`: the default role checker does not tell
  tenants apart. It receives the document for per-document decisions.
- Alias `subject_access` (who may link a document to which record, labels at view time) and, if you match parties,
  `party_resolver`.
- Alias `settings_provider` for per-tenant limits, retention, CSV dialect and confidence. The runtime-setting bridge
  serves instance-wide values only.
- Alias `storage.service` when your files live in per-tenant storage; `read()` and `delete()` receive the tenant.

### Scheduling and Messenger

- Run `nowo:document-extract:maintain` regularly (for example every 10 minutes). It purges files and data past
  retention, re-queues stalled documents and expired leases, and re-queues budget deferrals whose `retryAfter` has
  passed. Without it, budget-deferred documents are never retried.
- Set `messenger.enabled: true` and route `Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessExtraction` to an
  async transport (or set `messenger.transport`). Without Messenger, OCR and remote calls run inside the upload
  request.
- Keep `routing.processing_lease` (default 1 800 s) above the sum of the engine timeouts; the container build checks
  the built-in engines. Host engines' timeouts are yours to fit in.

### Enabling remote engines safely

Remote engines send the document to a third party. Every gate below must allow a call; leave any of them closed and no
document leaves the server.

1. **Install the SDK**: `composer require anthropic-ai/sdk symfony/http-client nyholm/psr7`.
2. **Register the engine**: `engines.anthropic.enabled: true`. Give the key through an env variable or the encrypted
   runtime setting `anthropic_api_key`, never in a committed file.
3. **State region and retention** (`engines.anthropic.region`, `engines.anthropic.retention`) as agreed with the
   provider; they are recorded on each extraction for administrators.
4. **Kill switch** (env-only): `remote.enabled: '%env(bool:DOCUMENT_EXTRACT_REMOTE)%'`. Setting the variable to
   false stops every remote call at once, whatever the tenants chose.
5. **Tenant opt-in**: list the tenants in `remote.tenants`, or alias `remote.tenant_policy` to a policy that records
   each tenant's consent and processor acknowledgement.
6. **Caps**: `remote.daily_calls` and `remote.daily_pages` default to 0 (no remote call at all). Set both (per
   tenant and UTC day) plus `remote.max_pages` per document, or alias `remote.budget_guard` to your own guard (token
   or cost caps); engines whose `meteredByHost()` is true skip the guard.
7. **Order**: keep `routing.prefer: local` so a paid call runs only when the local engines stay below
   `accept_confidence`.
8. **Review** stays mandatory: the model's answer is a proposal that a person approves.

Check the result with `nowo:document-extract:settings --tenant=<id>` and `nowo:document-extract:engines --tenant=<id>`.

### Known limitations to plan for

See "Known limitations" in [CHANGELOG.md](CHANGELOG.md). Those that affect an install: HEIC uploads are refused;
retention changes are not retroactive; the DBAL budget guard's `settle()` is a no-op; with a payload cipher the line
and movement tables stay empty; the `DocumentExtractUsage` entity is read with DBAL or DQL scalars.
