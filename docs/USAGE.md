# Usage

## Table of contents

- [Concepts](#concepts)
- [Taking a document in](#taking-a-document-in)
  - [Standard Symfony host](#standard-symfony-host)
  - [DDD / hexagonal host](#ddd--hexagonal-host)
  - [Idempotency and duplicates](#idempotency-and-duplicates)
- [Processing](#processing)
  - [Messenger retries, failure transport and idempotency](#messenger-retries-failure-transport-and-idempotency)
- [Reviewing from PHP](#reviewing-from-php)
  - [Rows of lines, taxes and movements (0.2)](#rows-of-lines-taxes-and-movements-02)
- [Reading approved documents](#reading-approved-documents)
- [Events](#events)
  - [Usage events and deduplication](#usage-events-and-deduplication)
- [Writing an engine](#writing-an-engine)
- [Budget guard](#budget-guard)
- [Party resolver](#party-resolver)
- [Subject access](#subject-access)
- [Access checker](#access-checker)
- [Per-tenant settings](#per-tenant-settings)
- [Payload cipher](#payload-cipher)
- [Malware scanner](#malware-scanner)
- [Source file store](#source-file-store)
- [Exports](#exports)
- [Console reference](#console-reference)
- [Personal data (GDPR)](#personal-data-gdpr)
- [Validation issues](#validation-issues)
- [Errors](#errors)
- [REST API](#rest-api)
- [Review pages](#review-pages)
  - [Rows in a deferred modal (0.2)](#rows-in-a-deferred-modal-02)
  - [Upload in a deferred modal (0.1.1)](#upload-in-a-deferred-modal-011)

## Concepts

| Term | Meaning |
| --- | --- |
| **Extraction** | One uploaded document and everything read from it (`Domain\Model\Extraction`), identified by a UUID v7 `DocumentId` |
| **Tenant** | Opaque `TenantId` the extraction belongs to (`default` in single-tenant applications) |
| **Actor** | Opaque `ActorId` of the uploader or reviewer (a user identifier, `cli:<name>`) |
| **Subject** | A record of **your** application the document belongs to (`SubjectRef(type, id)`: a company, an expense report…), stored by reference only |
| **Document type** | `receipt`, `invoice`, `bank_statement`, `transfer_receipt`, `card_statement`, `utility_bill` or yours: the JSON schema, normalisation, validation and CSV tables |
| **Engine** | Something that reads a document: a parser, the PDF text layer, OCR, a remote AI provider, or yours |
| **Status** | `queued` → `processing` → `pending_review` → `approved` / `rejected`; `deferred` (retry or budget), `failed` |

Every service of the bundle takes the tenant and the actor explicitly. Nothing is read from a session inside the
Application layer, so the same calls work in a controller, a command handler, a Messenger worker or the console.

## Taking a document in

`Nowo\DocumentExtractKitBundle\Application\IntakeService::intake(IntakeRequest)` checks the type, size and pages
against the tenant's limits, sniffs the media type from the bytes, refuses HEIC / HEIF (unless `engines.heic.enabled`), scans the file (mandatory),
asks your subject access whether the uploader may link it to the given records, stores it, inserts the extraction and
queues it after the commit. It returns the `Extraction` or throws `IntakeRefusedException` (`DOCX_001`, with a
`reason`). The file at `path` is copied by the store: delete your temporary file afterwards. PDF pages are counted by
`pdfinfo` (`PdfInspectorInterface`, poppler-utils) after the scan; a PDF whose pages cannot be counted is refused with
reason `pages`, so install poppler-utils wherever uploads are taken in.

### Standard Symfony host

```php
use Nowo\DocumentExtractKitBundle\Application\IntakeRequest;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ExpenseReceiptController
{
    public function __construct(private readonly IntakeService $intake)
    {
    }

    #[Route('/expenses/{id}/receipt', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function upload(Request $request, int $id): Response
    {
        $file = $request->files->get('receipt');
        try {
            $extraction = $this->intake->intake(new IntakeRequest(
                tenant: new TenantId('default'),
                actor: new ActorId($request->getUser() ?? 'anonymous'),
                documentType: 'receipt',
                path: $file->getPathname(),
                subjects: [new SubjectRef('expense', (string) $id)],
                idempotencyKey: $request->headers->get('Idempotency-Key'),
            ));
        } catch (IntakeRefusedException $e) {
            return new Response($e->reason, Response::HTTP_UNPROCESSABLE_ENTITY);   // type, size, pages, infected…
        }

        return new Response($extraction->id->value, Response::HTTP_ACCEPTED);
    }
}
```

### DDD / hexagonal host

Call the bundle from an application command handler; map your own value objects to the bundle's at the boundary.

```php
namespace App\Expenses\Application;

use App\Expenses\Domain\ExpenseId;
use App\Shared\Domain\OrganisationId;
use App\Shared\Domain\UserId;
use Nowo\DocumentExtractKitBundle\Application\IntakeRequest;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

final readonly class AttachReceiptHandler
{
    public function __construct(private IntakeService $intake, private ExpenseAccess $access)
    {
    }

    public function __invoke(AttachReceipt $command): string
    {
        $this->access->assertCanEdit($command->user, $command->expense);   // your own rule first

        $extraction = $this->intake->intake(new IntakeRequest(
            new TenantId($command->organisation->toString()),
            new ActorId($command->user->toString()),
            'receipt',
            $command->uploadedPath,
            [new SubjectRef('expense', $command->expense->toString())],
            $command->idempotencyKey,
        ));

        return $extraction->id->value;   // store it on your aggregate as a plain id
    }
}
```

The handler never names a Symfony, Doctrine or HTTP type of the bundle: `IntakeService` and the value objects are plain
PHP. Give the bundle its own entity manager (`doctrine.entity_manager`) when your aggregates live on another
connection.

### Idempotency and duplicates

- A retried upload with the same `idempotencyKey` (`[A-Za-z0-9._:-]{1,64}`) by the same uploader in the same tenant
  within 24 hours returns the first extraction; nothing new is stored.
- A file already taken in (same SHA-256 and document type in the tenant) gives a **new** extraction whose
  `duplicateOf` names the earlier one. With `intake.reuse_duplicates: true` the earlier extraction is returned instead,
  but only when it was uploaded by the same person for the same records and is neither rejected nor failed. An upload
  never returns another uploader's document.
- The review page shows the duplicate notice, with a link to the earlier upload, **only to a viewer who may view that
  earlier upload**. Anyone else sees the document as a first upload: no notice at all, so the page never reveals that
  someone else uploaded the same file (a neutral "uploaded before" notice would). `duplicateOf` itself stays on the
  extraction for your own code.

## Processing

Without Messenger the document is processed right after the intake, in the same request or command. With
`messenger.enabled: true` the intake dispatches `ProcessExtraction` (the id only) and a worker runs
`ExtractionPipeline::process()`:

```bash
bin/console messenger:consume async_documents --time-limit=3600
```

The pipeline claims the document (`processing`, a lease of `routing.processing_lease` seconds), copies the source file
to a private scratch file and runs the engine cascade. The outcome is one of:

| Status | When | Reason (`failure`) |
| --- | --- | --- |
| `pending_review` | An engine produced a result | — |
| `deferred` | A transient failure (retried after `routing.retry_delay`) | `engine_unavailable`, `source_unreadable` |
| `deferred` | Every allowed remote engine was refused by a budget | `budget` (with `retryAfter`; no attempt spent) |
| `failed` | Attempts exhausted, or nothing could read it | `engine_unavailable`, `no_engine`, `source_purged`, `document_type`, `too_many_accounts` |

A **Norma 43 file with several accounts** (Q-DX2-6) gives one extraction per account: the uploaded document is the
first account, each further account a new `pending_review` extraction of the same tenant, uploader, source file and
subjects, written in the same write unit (`split_group` = the first part's id, `split_part` 1, 2, …; one
`DocumentExtracted` per part). `engines.norma43.split_accounts: false` keeps the first account only (warning
`ACCOUNTS_IGNORED`); more than `engines.norma43.max_accounts` accounts fail the document (`too_many_accounts`). A
re-upload of the file points each part at the same part of the earlier upload; the source file is purged once no part
needs it, and erasing one part erases the whole file.

`DocumentExtracted` is dispatched for each of them. Run `nowo:document-extract:process <id>` to process a waiting
document by hand, and schedule `nowo:document-extract:maintain`: it re-queues documents left `queued` / `deferred`,
budget deferrals whose `retryAfter` passed, and `processing` documents whose lease expired (the worker died).

### Messenger retries, failure transport and idempotency

The bundle owns the retry of a document; Messenger's own retry only covers infrastructure errors.

- **Pipeline retries.** A transient engine failure ends the run as `deferred` and the pipeline dispatches a new
  `ProcessExtraction` with a `DelayStamp` of `routing.retry_delay` seconds (the transport must support delays, so use
  a broker such as Doctrine, Redis or AMQP with the delayed-message plugin, not `in-memory`). Each run that reaches the
  engines spends one attempt; at `routing.max_attempts` the document becomes `failed`. A budget refusal defers the
  document until `retryAfter` and **does not spend an attempt**.
- **Transport retry strategy.** Engine and provider errors never leave the handler, so they do not use Messenger's
  retries. Only a database failure is rethrown, and then the transport's `retry_strategy` applies. Keep it short and
  bounded:

  ```yaml
  framework:
      messenger:
          failure_transport: failed
          transports:
              async_documents:
                  dsn: '%env(MESSENGER_TRANSPORT_DSN)%'
                  retry_strategy: { max_retries: 3, delay: 1000, multiplier: 2, max_delay: 60000 }
              failed: 'doctrine://default?queue_name=failed'
  ```

- **Failure transport.** A message that exhausts the transport retries lands on the host's `failure_transport`. The
  message holds the extraction id only, so the failed queue stores no document content and no provider detail. Retry
  it with `messenger:failed:retry`; it is safe because the handler is idempotent.
- **Idempotency and the lease.** The pipeline claims a row by writing `processing` and `claimedAt` with a version check,
  so two workers (or a redelivery) never run the same document twice: the loser finds it claimed and returns without
  doing anything, and an unknown, erased or already decided document is ignored. A worker that dies mid-run leaves the
  row `processing`; after `routing.processing_lease` seconds `nowo:document-extract:maintain` re-queues it, and the
  next run spends the attempt it was already charged. A document that used every attempt is failed (`attempts`) and
  never run again, so a poisoned message cannot loop.
- **Visibility timeout.** Keep the transport's redelivery or visibility timeout above the processing lease, or the
  broker redelivers a message while the first worker still runs: harmless (the second run does nothing) but wasteful.

## Reviewing from PHP

`ReviewService` is what the review pages call. Every method takes the version the reviewer saw; a newer version throws
`StaleExtractionException` (`DOCX_003`: reload, do not repeat). The service does **not** check access: ask your access
checker first (the pages do).

```php
use Nowo\DocumentExtractKitBundle\Application\ReviewService;

$doc = $review->correct($tenant, $id, $version, $actor, ['number' => 'F-2026-0042', 'issuer.tax_id' => 'B12345674']);
$doc = $review->linkSubject($tenant, $id, $doc->version, $actor, new SubjectRef('supplier', '981'));
$doc = $review->approve($tenant, $id, $doc->version, $actor);      // or reject()
```

Corrections are `field path => string|null` over the type's `editableFields()` (`lines.3.amount` changes a field of an
existing row). Corrected fields get confidence 1, the payload is normalised and validated again and the parties are
matched again. Approving or rejecting fixes the retention dates of the source file and the data.

### Rows of lines, taxes and movements (0.2)

The lists a type opens to editing (`AbstractDocumentType::editableCollections()`: invoice and receipt `lines` and
`taxes`, bank statement `movements`) take rows added, changed, moved and removed. A row is addressed by its 0-based
position, which only means something at the version the reviewer saw:

```php
$lists = $review->collections($type); // ['lines' => ['max' => 500, 'fields' => ['description', 'quantity', …]], …]

$doc = $review->addRow($tenant, $id, $version, $actor, 'lines', ['description' => 'Delivery', 'amount' => '5.00']);        // at the end
$doc = $review->addRow($tenant, $id, $doc->version, $actor, 'taxes', ['rate' => '21', 'base' => '10.00', 'amount' => '2.10'], 0); // first
$doc = $review->editRow($tenant, $id, $doc->version, $actor, 'lines', 1, ['amount' => '5.50'], 0);   // change and move to the top
$doc = $review->removeRow($tenant, $id, $doc->version, $actor, 'movements', 41);
```

- Values are `row field => string|null` over the row fields (the `<collection>.*.<field>` paths of `editableFields()`),
  at most 500 bytes each; fields left out of `editRow()` keep their value. Anything else throws
  `InvalidReviewDataException` (`DOCX_004`) naming the list or the refused `<collection>.*.<field>` paths: an unknown or
  closed list, a missing row, a position outside the list, an empty new row, a full list (`Invoice::MAX_LINES`,
  `Invoice::MAX_TAXES`, `BankStatement::MAX_MOVEMENTS`).
- A newer version throws `StaleExtractionException` (`DOCX_003`), so two reviewers never overwrite each other's rows;
  only extractions pending review change.
- The whole payload is normalised and validated again (sums, balances, continuity…); the field confidence follows its
  row when rows shift, and changed or added fields get confidence 1. The `line` / `movement` query rows are rewritten in
  the same write unit. An `editRow()` that changes nothing writes nothing.
- Each change is audited as `correct` with `collection`, `rows_added`, `rows_removed`, `rows_changed` (never values)
  and dispatches `DocumentCorrected` after the commit.

## Reading approved documents

Consumers of approved data (billing, expenses, accounting) read through `ExtractionReaderInterface`, never the store:

```php
use Nowo\DocumentExtractKitBundle\Domain\Document\Invoice;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionReaderInterface;

$approved = $reader->approved($tenant, $documentId);   // null: unknown, other tenant, not approved or purged
if ($approved !== null && $approved->document instanceof Invoice) {
    $total  = $approved->document->total?->toString();    // Decimal, never a float
    $issuer = $approved->document->issuer->taxId;
}
```

`ApprovedDocument` carries the typed document (`Invoice`, `Receipt`, `BankStatement` or your type's object), the
canonical `payload` array, the `subjects`, `approvedBy` and `approvedAt`.

## Events

All events are plain classes in `Nowo\DocumentExtractKitBundle\Domain\Event`, dispatched through the PSR-14 dispatcher
after the commit, **at least once**: deduplicate on `eventId` (or `usageId`). They carry ids, codes and figures only,
never document content or names.

| Event | When | Notable fields |
| --- | --- | --- |
| `DocumentExtracted` | After each processing run | `status` (`pending_review`, `deferred`, `failed`), `engine`, `confidence`, `errorCount`, `reason`, `retryAfter`, `subjects`, `extractionVersion` |
| `DocumentApproved` | A reviewer approved | `reviewer`, `subjects`, `extractionVersion` |
| `DocumentRejected` | A reviewer rejected | `reviewer`, `subjects`, `extractionVersion` |
| `DocumentCorrected` | A reviewer corrected fields or rows (0.2) | `reviewer`, `fieldsChanged`, `collection`, `rowsAdded`, `rowsRemoved`, `rowsChanged`, `extractionVersion` |
| `DocumentErased` | An extraction was deleted | `reason` (`document`, `subject`, `tenant`), `subjects` |
| `ExtractionUsageRecorded` | After **every** engine call | see below |

Standard host:

```php
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentApproved;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class BookApprovedInvoice
{
    public function __construct(private ExtractionReaderInterface $reader, private ProcessedEvents $processed, private Ledger $ledger)
    {
    }

    public function __invoke(DocumentApproved $event): void
    {
        if ($event->documentType !== 'invoice' || !$this->processed->markOnce($event->eventId)) {
            return;   // another type, or already handled
        }
        $approved = $this->reader->approved($event->tenant, $event->documentId);
        if ($approved !== null) {
            $this->ledger->book($approved);
        }
    }
}
```

DDD host: the listener lives in your infrastructure layer and only translates the bundle event into your own message
(`$this->bus->dispatch(new InvoiceApproved($event->documentId->value, …))`), so your domain never depends on the bundle.

### Usage events and deduplication

`ExtractionUsageRecorded` is dispatched right after each engine call returns, before the outcome is written, so a paid
call is reported even when the run is then lost (and may be reported again when the run is repeated). Record it
idempotently on `usageId` (a UUID v7 chosen before the call):

```php
#[AsEventListener]
final readonly class RecordAiUsage
{
    public function __construct(private Connection $connection)
    {
    }

    public function __invoke(ExtractionUsageRecorded $usage): void
    {
        if ($usage->hostMetered || $usage->kind !== EngineKind::Remote) {
            return;   // your gateway already counted it, or a free local engine
        }
        // INSERT … ON CONFLICT (usage_id) DO NOTHING: a repeated delivery changes nothing
        $this->connection->executeStatement(
            'INSERT INTO ai_usage (usage_id, tenant, actor, engine, model, input_tokens, output_tokens, cost_micros, currency, estimated)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (usage_id) DO NOTHING',
            [$usage->usageId, $usage->tenant->value, $usage->actor->value, $usage->engine, $usage->model,
             $usage->inputTokens, $usage->outputTokens, $usage->estimatedCostMicros, $usage->costCurrency, (int) $usage->costEstimated],
        );
    }
}
```

Fields: `usageId`, `occurredAt`, `documentId`, `tenant`, `actor` (the uploader), `attempt`, `engine`, `kind`, `model`,
`pages`, `inputTokens`, `outputTokens`, `estimatedCostMicros` (millionths of `costCurrency`, ISO 4217; null when the
engine does not know), `costEstimated`, `latencyMs`, `succeeded`, `failureReason`, `hostMetered`, `subjects`. The
built-in Claude engine reports tokens; its cost is null unless your own engine supplies one.

## Writing an engine

Implement `Domain\Port\DocumentExtractorInterface`, or extend `Domain\Extraction\AbstractDocumentExtractor` (available,
local, not host-metered, pages-only estimate). Autoconfiguration tags it `nowo_document_extract_kit.extractor`; set a
`priority` on the tag to place it within its kind. Engines hold no per-request state and never log document content.

Example: an engine over your own AI gateway, which already meters and caps calls, reading the text an earlier engine
found (text only, so it needs `hasText()`):

```php
namespace App\Infrastructure\DocumentExtract;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineBudgetExceededException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\AbstractDocumentExtractor;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

final class GatewayExtractor extends AbstractDocumentExtractor
{
    public function __construct(private readonly AiGateway $gateway)
    {
    }

    public function name(): string { return 'gateway'; }

    public function kind(): EngineKind { return EngineKind::Remote; }   // the document leaves the host

    public function isAvailable(TenantId $tenant): bool { return $this->gateway->isConfiguredFor($tenant->value); }

    public function region(TenantId $tenant): ?string { return 'eu'; }

    public function retention(TenantId $tenant): ?string { return 'none'; }

    public function meteredByHost(): bool { return true; }   // the bundle's budget guard is skipped
    public function model(TenantId $tenant): ?string { return 'gateway-default'; }   // passed to a budget guard

    public function supports(ExtractionInput $input, DocumentTypeInterface $type): bool
    {
        return $input->hasText();
    }

    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate
    {
        try {
            $answer = $this->gateway->structured(
                organisation: $input->tenant->value,
                user: $input->actor->value,
                instructions: $type->instructions(),
                schema: $type->jsonSchema(),
                text: (string) $input->text,
            );
        } catch (GatewayQuotaExceeded $e) {
            throw new EngineBudgetExceededException('org_month_cost', $e->resetsAt);   // document deferred
        } catch (GatewayTimeout $e) {
            throw new EngineFailedException('timeout', transient: true, previous: $e);
        }
        if ($answer->fields === null) {
            throw new EngineDeclinedException();   // the next engine is tried
        }

        return new EngineCandidate(
            fields: $answer->fields,
            defaultConfidence: 0.8,
            model: $answer->model,
            usage: new EngineUsage($input->pages, $answer->inputTokens, $answer->outputTokens, $answer->costMicros, 'EUR', false),
        );
    }
}
```

Rules:

- `name()` is unique, `[a-z][a-z0-9_]{0,31}`. `kind()` is `Parser` (deterministic, free), `Local` (on this host) or
  `Remote` (the document leaves the host: kill switch, tenant opt-in, page cap and budget apply).
- Throw `EngineDeclinedException` when the input is not for you, `EngineFailedException` with a static reason code
  (`transient: true` for timeouts, rate limits, overload; `reachedProvider: false` only when you know nothing was sent, so
  the budget reservation is released; a timeout counts), `EngineBudgetExceededException` when your own cap refused the call.
- Fill `EngineCandidate::$text` (and `textConfidence`) when you read the document's text, so later engines can use it.
- An engine whose provider may train on submitted data must not be registered.
- Your engine's timeouts must fit in `routing.processing_lease` (the build checks only the built-in ones).

## Budget guard

The default guard caps calls and pages per tenant and UTC day, not spend: its `settle()` ignores the reported usage.
Replace it to enforce organisation budgets, per-user caps or money (`settle()` receives the tokens and cost the engine
reported):

```php
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetDecision;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetRequest;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;

final readonly class OrganisationBudgetGuard implements ExtractionBudgetGuardInterface
{
    public function __construct(private AiBudgets $budgets)
    {
    }

    public function reserve(BudgetRequest $request): BudgetDecision
    {
        $hold = $this->budgets->tryHold(
            organisation: $request->tenant->value,
            user: $request->actor->value,
            tokens: $request->estimatedInputTokens + $request->maxOutputTokens,
        );

        return $hold->granted
            ? BudgetDecision::grant($hold->id)
            : BudgetDecision::deny('org_month_tokens', $hold->resetsAt);   // code [a-z][a-z0-9_]{0,63}
    }

    public function settle(string $reservationId, EngineUsage $actual): void
    {
        $this->budgets->commit($reservationId, ($actual->inputTokens ?? 0) + ($actual->outputTokens ?? 0));
    }

    public function release(string $reservationId): void
    {
        $this->budgets->cancel($reservationId);
    }
}
```

```yaml
nowo_document_extract_kit:
    remote:
        budget_guard: App\Infrastructure\DocumentExtract\OrganisationBudgetGuard
```

`reserve()` runs before every metered remote call (built-in or yours; host-metered engines skip it). After the call the
pipeline settles the reservation with the real usage, or releases it when the provider was never reached. A denial
never fails the document: the pipeline tries the next engines and, when nothing else reads it, defers it until
`retryAfter`. A guard that throws counts as a denial (`guard_error`).

## Party resolver

Suggest your records for the parties a document names (issuer, recipient, merchant, account holder). Suggestions only:
never create, change or link records here.

```php
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;

final readonly class SupplierPartyResolver implements PartyResolverInterface
{
    public function __construct(private SupplierDirectory $suppliers)
    {
    }

    public function resolve(TenantId $tenant, ActorId $actor, string $documentType, string $role, Party $party): array
    {
        if ($role !== 'issuer' && $role !== 'merchant') {
            return [];
        }
        $matches = [];
        if ($party->taxId !== null && ($id = $this->suppliers->idByTaxId($tenant->value, $actor->value, $party->taxId)) !== null) {
            $matches[] = new PartyMatch(new SubjectRef('supplier', $id), 1.0, PartyMatch::TAX_ID_EXACT);
        }
        foreach ($this->suppliers->similarNames($tenant->value, $actor->value, (string) $party->name, 4) as [$id, $score]) {
            $matches[] = new PartyMatch(new SubjectRef('supplier', $id), $score, PartyMatch::NAME_SIMILAR);
        }

        return $matches;   // best first; the pipeline keeps 5
    }
}
```

It runs after validation and after every correction, as the uploader (the actor travels with the work: off-request
runs have no session), so return only records that actor may see. `Party` carries `name`, `taxId`, `iban`, `email`
and `country`. Configure it with `party_resolver: App\…\SupplierPartyResolver`.

## Subject access

Decide who may link a document to one of your records, and what the review page shows for it:

```php
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;

final readonly class HostSubjectAccess implements SubjectAccessInterface
{
    public function __construct(private RecordPermissions $permissions, private RecordLabels $labels)
    {
    }

    public function canLink(ActorId $actor, TenantId $tenant, SubjectRef $subject): bool
    {
        return $this->permissions->canEdit($tenant->value, $actor->value, $subject->type, $subject->id);
    }

    public function label(ActorId $viewer, TenantId $tenant, SubjectRef $subject): ?string
    {
        if (!$this->permissions->canView($tenant->value, $viewer->value, $subject->type, $subject->id)) {
            return null;   // hidden from that viewer
        }

        return $this->labels->of($subject->type, $subject->id);   // null when the record is gone
    }
}
```

`canLink()` is asked at intake for every subject (refusal: `DOCX_001` reason `subject`) and on every link. Labels are
never stored, so a renamed or erased record never lingers. Configure it with `subject_access: App\…\HostSubjectAccess`.

## Access checker

The review pages, the source download and the exports ask `AccessCheckerInterface::can($actor, $tenant, $action,
$document)` with `DocumentAction::View`, `Upload`, `Review`, `Approve` (approve and reject), `Link`, `Erase` or
`Export`. With a document, answer for that document (a document the actor may not view answers 404):

```php
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;

final readonly class PermissionAccessChecker implements AccessCheckerInterface
{
    public function __construct(private Permissions $permissions, private RecordPermissions $records)
    {
    }

    public function can(ActorId $actor, TenantId $tenant, DocumentAction $action, ?Extraction $document = null): bool
    {
        if (!$this->permissions->has($tenant->value, $actor->value, 'documents.' . $action->value)) {
            return false;
        }
        if ($document === null || $document->subjects === []) {
            return true;
        }
        foreach ($document->subjects as $subject) {   // may see the document when it may see one of its records
            if ($this->records->canView($tenant->value, $actor->value, $subject->type, $subject->id)) {
                return true;
            }
        }

        return false;
    }
}
```

```yaml
nowo_document_extract_kit:
    security:
        access_checker: App\Infrastructure\DocumentExtract\PermissionAccessChecker
```

The default checker (`security.access_roles` / `review_roles`) ignores tenants; a multi-tenant host must replace it.

## Per-tenant settings

```php
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractKitConfigProviderInterface;

final readonly class OrganisationSettings implements DocumentExtractKitConfigProviderInterface
{
    public function __construct(private OrganisationSettingsRepository $settings, private Secrets $secrets)
    {
    }

    public function remoteDailyCalls(TenantId $tenant): int { return $this->settings->int($tenant->value, 'docs.remote_calls', 0); }
    public function remoteDailyPages(TenantId $tenant): int { return $this->settings->int($tenant->value, 'docs.remote_pages', 0); }
    public function maxPages(TenantId $tenant): int { return 20; }
    public function maxBytes(TenantId $tenant): int { return 20 * 1024 * 1024; }
    public function retentionDays(TenantId $tenant): int { return 90; }
    public function pendingRetentionDays(TenantId $tenant): int { return 180; }
    public function dataRetentionDays(TenantId $tenant, string $documentType, ExtractionStatus $status): int
    {
        return $status === ExtractionStatus::Approved ? 0 : 90;
    }
    public function acceptConfidence(TenantId $tenant): float { return 0.85; }
    public function csvDelimiter(TenantId $tenant): string { return $this->settings->string($tenant->value, 'docs.csv_delimiter', ';'); }
    public function csvDecimal(TenantId $tenant): string { return ','; }
    public function anthropicModel(TenantId $tenant): string { return 'claude-haiku-5-5'; }
    public function anthropicApiKey(TenantId $tenant): ?string { return $this->secrets->get($tenant->value, 'anthropic'); }
}
```

Configure it with `settings_provider: App\…\OrganisationSettings`. It is asked on every use and every answer is
clamped; never cache the API key in a property (worker mode).

To answer the local vision model settings per tenant too (0.2), also implement `OpenAiCompatibleSettingsInterface`;
without it they come from the bundle configuration or the runtime settings:

```php
use Nowo\DocumentExtractKitBundle\Domain\Port\OpenAiCompatibleSettingsInterface;

final readonly class OrganisationSettings implements DocumentExtractKitConfigProviderInterface, OpenAiCompatibleSettingsInterface
{
    // … the methods above …
    public function openAiCompatibleModel(TenantId $tenant): ?string { return $this->settings->string($tenant->value, 'docs.local_model', null); }
    public function openAiCompatibleApiKey(TenantId $tenant): ?string { return $this->secrets->get($tenant->value, 'local_model'); }
}
```

## Payload cipher

```php
use Nowo\DocumentExtractKitBundle\Domain\Port\PayloadCipherInterface;

final readonly class SodiumPayloadCipher implements PayloadCipherInterface
{
    public function __construct(private TenantKeys $keys)
    {
    }

    public function encrypt(TenantId $tenant, string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($plaintext, $nonce, $this->keys->of($tenant->value)));
    }

    public function decrypt(TenantId $tenant, string $ciphertext): string
    {
        $raw   = base64_decode($ciphertext, true) ?: throw new \RuntimeException('Invalid ciphertext.');
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->keys->of($tenant->value));

        return $plain === false ? throw new \RuntimeException('Cannot decrypt.') : $plain;
    }
}
```

`storage.payload_cipher: App\…\SodiumPayloadCipher` encrypts the payload, issues, field confidence and party
candidates; the line and movement query tables are then not written. Keys never go in the repository. A host with its
own encryption bundle aliases the port to an adapter over it.

## Malware scanner

The scan is mandatory and fails closed. A scanner returns `ScanVerdict::Clean`, `Infected` or `Error` and never
throws. When your object storage already scans what it receives, return its verdict:

```php
use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;

final readonly class StorageVerdictScanner implements MalwareScannerInterface
{
    public function __construct(private ScanningStorage $storage)
    {
    }

    public function scan(string $path): ScanVerdict
    {
        try {
            return match ($this->storage->scanFile($path)) {   // your store's own verdict
                'clean'    => ScanVerdict::Clean,
                'infected' => ScanVerdict::Infected,
                default    => ScanVerdict::Error,             // pending or unknown: refuse
            };
        } catch (\Throwable) {
            return ScanVerdict::Error;
        }
    }
}
```

```yaml
nowo_document_extract_kit:
    scanner:
        service: App\Infrastructure\DocumentExtract\StorageVerdictScanner
```

## Source file store

`storage.service` names a `SourceFileStoreInterface` (`put()`, `read()` returning a stream, `delete()`, all with the
`TenantId`). References are opaque to the bundle; a store must refuse a reference of another tenant. The bundle
calls `put()` only after a clean scan.

## Exports

```php
use Nowo\DocumentExtractKitBundle\Application\ExportService;

$out = fopen('php://temp', 'w+');
$count = $exports->export($tenant, 'invoice', 'csv', $out, table: 'lines', subject: new SubjectRef('supplier', '981'));
```

Only approved extractions are exported (at most `export.max_documents`). `json` writes a versioned envelope
(`{"format": "nowo.document-extract", "format_version": 1, "document_type", "schema_version", "documents": [{"id",
"status", "subjects", "approved_at", "engine", "confidence", "data"}]}`); `csv` writes one table per call: `header`
(all types), `lines` (invoice, receipt), `taxes` (invoice), `movements` (bank statement), each row prefixed with
`document_id`, `subjects` and `approved_at`, in the tenant's dialect. Pass `visible:` (a closure over `Extraction`)
to keep only the documents the actor may export; the export page does. An unknown format, type or table throws
`ExportRefusedException` (`DOCX_007`). Add a format by implementing `ExportFormatterInterface` (autoconfigured).

## Console reference

Multi-tenant hosts (`tenant.required`) pass `--tenant` to every command that has it. The console actor is
`cli:<name>`.

| Command | Arguments and options | What it does |
| --- | --- | --- |
| `nowo:document-extract:intake` | `file`, `--type`, `--tenant`, `--actor=cli`, `--subject=type:id` (repeatable), `--idempotency-key` | Scan, store and queue a file; prints `<id> <status>` |
| `nowo:document-extract:process` | `id` | Process a queued or due deferred document now; prints the status |
| `nowo:document-extract:maintain` | `--stalled-minutes=30`, `--limit=500` | Purge sources and data past retention, re-queue waiting documents, forget day-old retry keys |
| `nowo:document-extract:engines` | `--tenant`, `--check` | The engines in cascade order (kind, availability, host-metered, region, retention), then the external programs `pdfinfo`, `pdfseparate`, `pdfunite`, `pdftotext`, `pdftoppm`, `tesseract` and `prlimit` with whether each is executable; `--check` exits 1 when a needed one is missing (`prlimit` only while `engines.memory_limit` is set or remote engines are on, `pdfseparate` / `pdfunite` only while remote engines are on): a deploy or health check |
| `nowo:document-extract:settings` | `--tenant` | Every setting with its type, default and effective value (a secret shows only whether it is set) |
| `nowo:document-extract:export` | `type`, `format=json`, `--table=header`, `--tenant`, `--output` (`-o`) | Export approved extractions |
| `nowo:document-extract:personal-data` | `scope` (`actor`, `subject`, `party`, `document`, `tenant`), `value`, `--erase`, `--tenant`, `--all-tenants` (actor only), `--by=cli` | Export or erase personal data (exit 1 when rows remain) |
| `nowo:document-extract:mask-cards` | `--batch=200`, `--max-batches=0`, `--after=<id>`, `--tenant`, `--dry-run` (0.2.1) | Rewrite the card numbers of rows stored by 0.1 masked, in the stored JSON and the line / movement rows; each row only at the version read, without raising it; prints counts and, with `-v`, the last id of each batch to resume from |

```bash
bin/console nowo:document-extract:intake var/in/ticket.jpg --type=receipt --subject=expense:42
bin/console nowo:document-extract:export invoice csv --table=lines -o var/invoice-lines.csv
bin/console nowo:document-extract:maintain        # cron / Scheduler, e.g. every 15 minutes
bin/console nowo:document-extract:engines --check # after a deploy: exit 1 when pdfinfo & co. are missing
```

Without `pdfinfo` every PDF upload is refused with reason `pdf_inspector_missing` (logged as an error), never as
"too many pages"; without `prlimit` the programs run without `engines.memory_limit` and every run logs a warning.

## Personal data (GDPR)

`Nowo\DocumentExtractKitBundle\Application\PersonalData`:

| Call | Scope |
| --- | --- |
| `export(?TenantId, ActorId)` / `eraseActor(?TenantId, ActorId, ActorId $by)` | Extractions an actor uploaded or reviewed in the tenant (`null`: every tenant, an explicit operator choice); erasure replaces the actor id with `erased` |
| `exportSubject(TenantId, SubjectRef)` / `eraseSubject(TenantId, SubjectRef, ActorId $by)` | Documents linked to one of your records: erased when linked only to it, else unlinked; the record also leaves the party candidates of every document of the tenant, linked or not |
| `findByPartyKey(TenantId, string)` | Documents whose parties carry that tax id, IBAN or e-mail (matched by keyed hash; needs `party_keys.enabled`) |
| `eraseDocument(TenantId, DocumentId, ActorId $by)` | One extraction and its source file |
| `eraseTenant(TenantId, ActorId $by)` | Every extraction of a tenant (organisation deletion) |

The erase calls return an `ErasureResult` (`done`, `remaining`, `isComplete()`): they loop in bounded batches of
`PersonalData::BATCH` until nothing matches, and report rows that kept changing concurrently as `remaining`. Each erased extraction dispatches `DocumentErased`, so you drop your own links to it. Erasure (like the maintenance
command) reads and writes metadata only, so a row whose extracted data cannot be decrypted (a lost or rotated
cipher key) is still erased or unlinked; such a row loses all its party candidates, since they cannot be filtered
without reading them (logged with the document id and the exception class). `eraseActor` with the placeholder
`erased` itself does nothing. From the console:

```bash
bin/console nowo:document-extract:personal-data subject customer:77 --erase --by=dpo
bin/console nowo:document-extract:personal-data party ES12345678Z
```

See [PRIVACY.md](PRIVACY.md).

## Validation issues

Each document type validates its payload deterministically and lowers the confidence of the fields involved. Issues
are `error` (approval still possible, the reviewer sees them) or `warning`:

| Code | Severity | Meaning |
| --- | --- | --- |
| `FIELD_MISSING` | error / warning | A required (error) or expected (warning) field is empty |
| `TOTAL_MISMATCH`, `LINES_SUM_MISMATCH`, `LINE_AMOUNT_MISMATCH` | error | Totals do not add up |
| `TAX_AMOUNT_MISMATCH`, `TAX_TOTAL_MISMATCH`, `TAX_EXCEEDS_TOTAL` | error | Tax breakdown inconsistent |
| `TAX_BASE_MISMATCH` | warning | The sum of the tax bases does not match the subtotal |
| `TAX_ID_INVALID` / `TAX_ID_UNVERIFIED` | error / warning | Tax id with a wrong check digit / of a format the bundle cannot verify |
| `IBAN_INVALID` | error | IBAN check digits wrong |
| `DUE_BEFORE_ISSUE`, `PERIOD_INVALID` | error | Dates out of order |
| `BALANCE_MISMATCH`, `BALANCE_CONTINUITY` | error | Opening balance + movements ≠ closing balance; running balances break |
| `MOVEMENT_OUT_OF_PERIOD`, `NO_MOVEMENTS` | warning | Statement movements outside the period, or none |
| `BIC_INVALID`, `CUPS_INVALID` | error | BIC (ISO 9362) or electricity / gas supply point id (CUPS control letters) wrong |
| `AMOUNT_NOT_POSITIVE`, `DATE_IN_FUTURE` | error | Transfer amount zero or negative; execution date after today |
| `AMOUNT_DUE_EXCEEDS_BALANCE` | warning | Card statement amount due above the new balance |
| `ACCOUNTS_IGNORED` | warning | A Norma 43 file holds more accounts and `engines.norma43.split_accounts` is off |
| `DELIVERY_BEFORE_ISSUE` | error | Purchase order delivery date before its order date (0.2.1) |
| `NEGATIVE_QUANTITY` | error | Delivery note line with a negative quantity (0.2.1) |
| `NO_LINES` | warning | Purchase order or delivery note without any line (0.2.1) |
| `CURRENCY_MISSING`, `NEGATIVE_TOTAL`, `CORRECTED_INVOICE_MISSING` | warning | Missing currency, negative total on an invoice that is not a credit note, credit note without the corrected invoice number |

## Errors

| Code | Exception | HTTP (pages) | Meaning |
| --- | --- | --- | --- |
| `DOCX_001` | `IntakeRefusedException` | 422 | Intake refused; `reason`: `type`, `size`, `pages` (too many), `pdf_unreadable` (broken, encrypted or ambiguous PDF), `pdf_inspector_missing` (`pdfinfo` not installed), `empty`, `infected`, `scan_failed`, `document_type`, `storage`, `converter` (HEIC / HEIF without `engines.heic`), `subject`, `idempotency_key` |
| `DOCX_002` | `ExtractionNotFoundException` | 404 | Unknown id, or another tenant's (ids cannot be probed) |
| `DOCX_003` | `StaleExtractionException` | 409 | Changed since loaded: reload, do not repeat |
| `DOCX_004` | `InvalidReviewDataException` | 422 | Corrections do not fit the type (`fields` lists the paths) |
| `DOCX_005` | `EngineFailedException` | — | An engine failed (static `reason`, `transient`) |
| `DOCX_006` | `EngineDeclinedException` | — | An engine cannot read this input (the next one is tried) |
| `DOCX_007` | `ExportRefusedException` | 404 | Unknown format, type or table |
| `DOCX_008` | `AccessDeniedException` | 403 | The actor may not do this |
| `DOCX_009` | `EngineBudgetExceededException` | — | A host cap refused a remote call (document deferred) |
| `CONFLICT_001` / `CONFLICT_002` | transaction contract | 409 | Lasting lock conflict; `CONFLICT_001` nothing committed (`Retry-After`), `CONFLICT_002` part committed |

Every exception extends `DocumentExtractKitException` with `errorCode()` and `messageKey()` (translation domain
`NowoDocumentExtractKitBundle`). Messages are static: they never quote a document value, a file name or a key.

## REST API

`api.enabled: true` adds a versioned REST API (`/api/document-extract/v1` by default) for upload, list, status, typed
result, corrections, approve / reject and links, with the same access checks, idempotency and audit as the pages.
Reference, curl examples and the OpenAPI contract: [API.md](API.md).

## Review pages

The review pages are opt-in: set `ui.enabled: true` and import the routes through the bundle's route loader (a
programmatic loader, so the import stays valid and adds nothing while the pages are off):

```yaml
# config/routes/nowo_document_extract_kit.yaml
nowo_document_extract_kit:
    resource: .
    type: nowo_document_extract_kit
```

The pages live under `ui.path_prefix` (default `/document-extract`); see
[INSTALLATION.md](INSTALLATION.md#review-pages) for the firewall. The pages and the actions they check:

| Page | Path | Action checked |
| --- | --- | --- |
| List (filter `?status=`, `?subject_type=&subject_id=`) | `GET {prefix}` | `view` |
| Upload (`?subject_type=&subject_id=` pre-links a record; a full page, or the fragment of the upload dialog) | `GET/POST {prefix}/upload` | `upload` |
| Review | `GET {prefix}/{id}` | `view` |
| Source preview / download | `GET {prefix}/{id}/source` | `view` |
| Correct | `POST {prefix}/{id}/correct` | `review` |
| Add / edit / remove a row (a full page, or the fragment of the row dialog; `?version=` the version shown) | `GET/POST {prefix}/{id}/rows/{collection}/add`, `/{index}/edit`, `/{index}/remove` | `review` |
| Approve / reject | `POST {prefix}/{id}/approve`, `/reject` | `approve` |
| Link / unlink a record | `POST {prefix}/{id}/link`, `/unlink` | `link` |
| Export | `GET {prefix}/export/{type}.{format}` (`?table=`) | `export` |

### Rows in a deferred modal (0.2)

On the review page each editable list (`lines`, `taxes`, `movements`) is a table of its own, below the extracted fields,
paged by `ui.per_page` (`?lines_page=`, `?movements_page=`…), so a statement with thousands of movements renders one
page. For a reviewer of a document pending review:

- **Add a row**, **Edit** and **Remove** are plain links to `{prefix}/{id}/rows/{collection}/add`,
  `/{index}/edit` and `/{index}/remove` (the no-JavaScript path and the deep link) that open the small form in one
  deferred row dialog (`#document-extract-row-dialog`, `data-testid="document-extract-row-dialog"`), like the upload
  dialog: `X-Nowo-Dialog: 1` answers the fragment (`_row_fragment.html.twig`), anything else the full page
  (`row.html.twig`); both vary on the header.
- The row form (`RowType`, `document_extract_row[field_<name>]`) has one field per row field and an optional
  **Position** (1-based; empty keeps the row in place, or adds it at the end). Remove asks a confirm that shows the row's
  values (`document_extract_row_remove`, the version only).
- Every opener carries the version shown (`?version=`) and the form posts it back: when the document changed since (a
  row added or removed by someone else shifts the positions), the page answers `409` `DOCX_003` and nothing is written;
  inside the dialog the save-failed message tells the reviewer to reload.
- A refused row (validation, a value over 500 characters, a position outside the list, an empty new row, a full list,
  CSRF) answers `422` with the form again; a saved row answers `204` + `X-Nowo-Redirect` back to the review page, on the
  table page of the row (`303` on the full page).
- Access `review` as for corrections; another tenant's document, a list the type does not open or a row that does not
  exist answer `404`. Viewers without `review` see the tables without openers and no dialog.

### Upload in a deferred modal (0.1.1)

The upload form is a small form, so it opens in a deferred modal (REQ-UI-001 modals rule 8) with UiKit's
[remote form dialog](https://github.com/nowo-tech/UiKitBundle/blob/main/docs/USAGE.md#remote-form-dialog-228) (UiKit
2.28 or later; the bundle already needs 2.82). Nothing to configure:

- The list page's **Upload a document** action is a plain link to `GET {prefix}/upload` (the no-JavaScript path and the
  deep link) that carries the `nowo_ui_remote_form_opener()` attributes, and the list page holds the empty
  `remote_form_dialog` shell (`#document-extract-upload-dialog`, `data-testid="document-extract-upload-dialog"`; only for a
  viewer who may upload). The shell loads nothing until it is opened.
- The same upload URL answers both modes. With the `X-Nowo-Dialog: 1` request header it answers the form as a fragment
  (`_upload_fragment.html.twig`: the form, the root errors as `role="alert"`, and the actions row that UiKit moves into the
  dialog footer); without it, the full page. Both answers carry `Vary: X-Nowo-Dialog` and `Cache-Control: no-store`.
- An invalid or refused submit (validation, CSRF, intake limits, malware scan) answers `422` with the fragment again, so it
  re-renders inside the dialog and focus goes to the first invalid control. A stored upload answers `204` +
  `X-Nowo-Redirect: {prefix}/{id}` inside the dialog (the browser lands on the review page) and the usual `303` on the full
  page. The file travels as a multipart `fetch`.
- Nothing is relaxed: the CSRF token, the access check (`upload`), the upload validation and the intake limits (size, media
  type, pages, malware scan) run for both modes. `X-Nowo-Dialog` only selects the template and the success answer.
- Focus returns to the opener when the dialog closes. To open the dialog from your own record page, link to the upload page
  with `nowo_ui_remote_form_opener()` and include the `remote_form_dialog` partial once on that page; the plain link keeps
  working without JavaScript. `nowo_ui_kit.remote_dialog.direct_get` (UiKit 2.73) is not enabled by the bundle: with it, a
  top-level visit of the upload URL would redirect to the owning page instead of showing the form.

The source is served with `X-Content-Type-Options: nosniff` and a strict `Content-Security-Policy` (`sandbox` for
images; `object-src 'self'` for PDFs). Link to the upload page from your own record pages to attach a document to a
record, for example `path('nowo_document_extract_kit_upload', {subject_type: 'expense', subject_id: expense.id})`.
