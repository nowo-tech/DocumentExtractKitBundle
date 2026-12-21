# Concurrency (REQ-RUNTIME-003)

## Table of contents

- [Principles](#principles)
- [Write paths](#write-paths)
- [Optimistic versions](#optimistic-versions)
- [Write units and conflict codes](#write-units-and-conflict-codes)
- [Intake idempotency](#intake-idempotency)
- [Processing lease](#processing-lease)
- [Budget reservations](#budget-reservations)
- [Events: at least once](#events-at-least-once)
- [Host rules](#host-rules)
- [Tests](#tests)
- [Residual risk](#residual-risk)

## Principles

- Every extraction row carries a `version`. Every change is a conditional
  `UPDATE … WHERE id = ? AND version = ?` that bumps it; the child rows (subjects, party keys, lines, movements) are
  rewritten in the same transaction. There is no read-then-write without that fence.
- Writes run through `WriteRunnerInterface`, a transaction-doctrine write unit around one DBAL transaction on the
  bundle's connection. The bundle never persists, flushes, clears or resets an entity manager.
- Events are dispatched after the commit and are at least once; consumers dedupe on their ids.
- Counters (daily remote budget) move only through atomic conditional `UPDATE`s.

## Write paths

| Write path | Concurrency control | When it loses |
| --- | --- | --- |
| Intake insert | Insert-or-ignore on the unique key (`tenant`, `uploaded_by`, `idempotency_key`) | The concurrent retry's row is returned; the unused source copy is deleted |
| Claim (`queued` / due `deferred` → `processing`) | Conditional update on the version read, `attempts + 1`, `claimed_at = now` | Another worker claimed it: nothing happens (`process()` returns null) |
| Outcome (`processing` → `pending_review` / `deferred` / `failed`) | Conditional update on the **claimed** version | The document was erased, or re-queued after its lease and claimed again: the late result is dropped |
| Correct / approve / reject (`pending_review` only) | Conditional update on the version the reviewer saw | `DOCX_003` (409): reload and decide again |
| Add / edit / remove a row (`pending_review` only, 0.2) | The row's position is checked at the version the reviewer saw (the opener's `?version=` and the posted version), then a conditional update on that version; the `line` / `movement` rows are rewritten in the same write unit | `DOCX_003` (409): reload; a shifted list never lets an edit land on another row |
| Link / unlink a host record (any status until the data is purged) | Conditional update on the version the reviewer saw | `DOCX_003` (409): reload |
| Maintenance: purge source / data, re-queue | Conditional update on the version just read | Skipped this round; the next run retries |
| Erase actor / unlink subject | Conditional update on the version just read | Not counted; call again |
| Erase document / tenant | Delete by id inside a write unit | — |
| Three-way match proposals (0.2.1) | Rebuilt for the document's old and new order groups inside the write unit of every pipeline outcome and review write | A concurrent write of another document of the group may leave that document's proposals slightly stale until either is written again (they are suggestions; a reviewer decides). Two write units saving the same proposal both succeed: the save is an upsert (insert-or-ignore, then update), the later one wins |
| Three-way match decision (0.2.1) | Checks the version of the document the reviewer saw (not raised), then stores the decision and rebuilds the group in one write unit | `DOCX_003` (409) when that document changed: reload. Two reviewers deciding the same pair (from either side) are last-writer-wins: the version is not raised by a decision |
| Card number rewrite (`mask-cards`, 0.2.1) | Conditional update of the payload on the version read, without raising it; the query rows in the same write unit | Skipped and counted: the newer write is masked already |
| Budget reserve | `UPDATE … SET calls = calls + 1, pages = pages + :p WHERE … AND calls + 1 <= cap AND pages + :p <= cap` after an insert-or-ignore of the day row | 0 rows: denied (`tenant_day_quota`), retry next UTC midnight |
| Budget release | `UPDATE … SET calls = calls - 1, pages = pages - :p WHERE … AND calls >= 1 AND pages >= :p` | — |
| Idempotency key expiry | Batched `UPDATE … SET idempotency_key = NULL WHERE created_at < now − 24 h` | — |

## Optimistic versions

The review page and every review form carry the version shown. `ReviewService` reads the extraction in the tenant,
checks it is still `pending_review` and still at that version, and writes conditionally on it. If anything changed
since (another reviewer, a re-extraction, an erasure, a purge), nothing is written and `StaleExtractionException`
(`DOCX_003`, HTTP 409, no `X-Conflict-Code`) asks the reviewer to reload. This is a domain conflict, not a lock
conflict: replaying it would overwrite someone else's decision.

The first decision wins: two reviewers approving the same version produce one `approved` row and one `DOCX_003`.

## Write units and conflict codes

`DbalWriteRunner` wraps each write in a transaction-doctrine write unit: a deadlock, lock-wait timeout or
serialization failure is replayed (`doctrine.max_replays`, default 3, full jitter). Inside a host transaction the unit
runs once as a nested level (savepoint). After the last attempt:

| Code | Meaning | HTTP | Headers |
| --- | --- | --- | --- |
| `CONFLICT_001` | Lasting lock conflict, nothing committed: safe to retry | 409 | `X-Conflict-Code: CONFLICT_001`, `Retry-After` |
| `CONFLICT_002` | Lasting lock conflict after part of the work committed | 409 | `X-Conflict-Code: CONFLICT_002` (no `Retry-After`) |
| `DOCX_003` | Stale review (version changed) | 409 | none; reload |

## Intake idempotency

- A client that retries an upload (timeout, double click, redelivered message) sends the same `idempotencyKey`
  (`[A-Za-z0-9._:-]{1,64}`). Within 24 hours, the same tenant + uploader + key returns the first extraction; it
  never matches another uploader.
- Two concurrent retries both pass the read check; the unique key (`tenant`, `uploaded_by`, `idempotency_key`) lets
  exactly one insert win. The loser gets the winner's extraction and its own stored copy is deleted.
- `nowo:document-extract:maintain` clears keys older than a day, so the same key may be used again later.
- Same file without a key: a new extraction marked `duplicateOf` (never another uploader's document). With
  `intake.reuse_duplicates`, the earlier extraction is returned only when it is the same uploader's, for the same
  records, and neither rejected, failed nor purged.

## Processing lease

- A claim stamps `claimed_at`. The document belongs to that worker for `routing.processing_lease` seconds (default
  1 800, 60..86 400). The container build refuses a lease shorter than the built-in engines can run:
  `pdf_text.timeout + pdf_info.timeout + tesseract.timeout × (tesseract.max_pages + 1)` plus, when the Claude engine is on,
  `anthropic.timeout` (no SDK retries). Host engines must fit their own timeouts in.
- `nowo:document-extract:maintain` re-queues `processing` rows only after the lease expired (the worker died), and
  `queued` / transient `deferred` rows untouched for `--stalled-minutes` (default 30). A document still inside its
  lease is never re-queued, so a slow paid call is not started twice by the sweep.
- If a worker outlives its lease and the document was re-queued and claimed again, its final write fails on the
  version and is dropped; the newer run wins.
- Messenger: `ProcessExtraction` carries the id only. A redelivered message finds the document claimed or already
  processed and does nothing. A transient failure defers the document and re-dispatches it with a `DelayStamp`
  (`routing.retry_delay`); after `routing.max_attempts` it fails.

## Budget reservations

- Before a remote call that the host does not meter itself, the pipeline asks
  `ExtractionBudgetGuardInterface::reserve()`. A grant carries a `reservationId`; after the call the pipeline calls
  `settle(reservationId, actualUsage)` when the provider was reached and `release(reservationId)` when it was not
  (declined, budget exceeded, failure before the provider). The built-in remote engines release only when no connection
  was made: a call cut by its time limit or by a lost connection keeps its reservation. A failing guard is logged and never breaks the run; a
  guard that throws on `reserve()` counts as a denial (`guard_error`).
- A denial with a `retryAfter` (or an engine's `EngineBudgetExceededException`) defers the document with failure
  `budget`, without spending an attempt. It is **not** re-dispatched by the pipeline; the maintenance command re-queues
  it once `retryAfter` has passed.
- Default DBAL guard: two workers can never both take the last unit (single conditional `UPDATE`); `settle()` is a
  no-op because the reservation already holds the call and its pages.

## Events: at least once

- `DocumentExtracted`, `DocumentApproved`, `DocumentRejected` and `DocumentErased` are dispatched after their commit
  and carry `eventId` (UUID v7), `occurredAt` and, except `DocumentErased`, the `extractionVersion`. A consumer that
  may see one twice (a retried Messenger handler of its own) dedupes on `eventId`, or ignores an event whose version
  is older than what it already stored.
- `ExtractionUsageRecorded` is dispatched **right after each engine call**, before the outcome is written, so a paid
  call is reported even when the run is then lost (lease expired, erased meanwhile, worker crash after the call).
  Each call gets its own `usageId` (UUID v7, generated before the call) and the `attempt` number. Delivery is at least
  once: **dedupe on `usageId`**. Usage of a `meteredByHost()` engine is flagged `hostMetered: true` so the host does
  not count it twice. A failing usage listener is logged and does not break the run.
- Like every event, the `approve` / `automatic` audit entry and `DocumentApproved` (`automatic: true`) of an
  auto-approval are written **after** the commit of the approval: a crash (or a failing audit sink) between the
  commit and them leaves an approved row (`decided_automatically` true, the system actor as reviewer) without its
  audit entry or event. Moving them into the write unit would dispatch events for writes that may still roll back, and
  the audit sink is the host's (not transactional with the bundle's tables): the announcement may be lost, but is
  never sent for a write that did not happen (ZNT-I8). A host that must not miss one reconciles: approved rows with `decided_automatically` true
  and no matching `approve` audit entry are the ones to announce again.

## Host rules

- Do not wrap a bundle call in a host transaction you then roll back after the bundle's events were dispatched; the
  events would describe writes that no longer exist.
- Do not clear the entity manager for the bundle: it does not use one.
- Treat `CONFLICT_001` as retryable after `Retry-After`; treat `DOCX_003` as "reload and decide again".
- Schedule `nowo:document-extract:maintain`; without it expired leases and budget deferrals stay where they are.

## Tests

`tests/Integration/Database/ConcurrencyTest` uses two connections on MySQL 8.4, MariaDB 11.4 and PostgreSQL 17
(`make test-with-db`; the race tests skip on SQLite):

- one of two reviewers wins the same version, the other gets the stale answer;
- a retry key raced from two connections keeps one row;
- the daily cap holds across connections;
- a held row lock ends as a conflict.

`BudgetAndWritesTest` and `DbalExtractionStoreTest` cover the conditional updates, the stalled query and the
idempotency key expiry; unit tests cover the pipeline's claim, lease, deferral and usage-event order.

## Residual risk

- A worker that dies **during** a paid call is re-queued after the lease and may pay for the call again. Both calls
  are reported (different `usageId`s) and counted by the guard.
- A document re-queued by the sweep while a `DelayStamp` retry is still in flight gets two messages; the second finds
  it claimed or processed and does nothing.
- Linking or unlinking a record while the document is `processing` bumps its version; the worker then re-reads the
  row and, when it still holds the same claim, applies its outcome to the newer version (up to three tries), so the
  paid result is kept. An erasure, a decision or a re-queue after the lease wins over the outcome.
- Three-way match proposals are derived data: two documents of one order written at the same time by two workers
  may each rebuild the group without seeing the other's write, so a proposal or an issue can lag until the next write
  of either. Purging or erasing a document drops its rows, but the issues of the rest of its group are recomputed only
  when one of them is written again. The issues of a proposal sum the deliveries of the whole group, including
  delivery notes the viewer may not open (SECURITY, "Three-way match").
- The proposal rows are written with an upsert, so a rebuild of the same pair by two write units never fails on the
  primary key (with a delete-then-insert, PostgreSQL raised a unique violation for the second one, which is not
  replayed). The rebuild cost is bounded (`max_group` 2..50, hash-map line pairing, `max_lines`), so a large group
  does not hold the write unit's locks for long.
- `deleteMatches()` runs on every erasure and data purge, even with the match off: **without the two 0.2.1 tables
  those writes fail** (UPGRADING, "Database schema: three-way match"). Run the migration before deploying.
- A run that never finishes (the worker dies on the same file every time) is re-queued after each lease until
  `routing.max_attempts` claims are used; the next claim then fails the document with reason `attempts` without
  running any engine.
