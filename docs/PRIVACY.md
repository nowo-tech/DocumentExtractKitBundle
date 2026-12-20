# Privacy (GDPR)

## Table of contents

- [Roles](#roles)
- [What is stored](#what-is-stored)
- [What is never stored or logged](#what-is-never-stored-or-logged)
- [Retention](#retention)
- [Data-subject requests](#data-subject-requests)
- [Remote processors](#remote-processors)
- [Encryption at rest](#encryption-at-rest)
- [Automated decisions](#automated-decisions)
- [Events and the audit trail](#events-and-the-audit-trail)
- [Host checklist](#host-checklist)

## Roles

The host application is the controller of the documents its users upload. The bundle stores and processes them on
the host's behalf and gives the host the hooks it needs for retention, access, export and erasure. When a tenant opts
in to a remote engine, that provider becomes a (sub)processor of the host: the host needs a data-processing agreement
with it and must tell its tenants.

Documents such as invoices, receipts and bank statements carry personal data: names, addresses, tax ids (NIF / NIE),
IBANs, e-mail addresses and, in bank statements, a person's movements.

## What is stored

| Where | Data | Personal data |
| --- | --- | --- |
| Source store (`storage.directory` or the host store) | The uploaded file, as uploaded | Everything printed on the document |
| `document_extraction` | Ids, tenant, type, status, version, source reference, media type, size, SHA-256 of the file, pages, uploader and reviewer ids, engine, model, confidence, `payload` (the extracted fields), `issues` (codes and field paths), `field_confidence`, `party_matches` (host record references, confidence, reason), failure code, attempts, `duplicate_of`, idempotency key and request fingerprint (24 h; SHA-256 of the file hash, type and record references, no content), provider region and retention, `decided_automatically` and `reopen_until` (automatic approvals), dates | Uploader / reviewer ids; the payload holds the parties' names, tax ids, IBANs, e-mails, addresses |
| `document_extraction_subject` | Links to host records (type, id) | Pseudonymous references |
| `document_extraction_party_key` | Only with `party_keys.enabled`: HMAC-SHA256 (env-only secret, tenant-bound) of each party's normalised tax id, IBAN and e-mail, with the key id, for search | Pseudonymous (keyed; without the secret a reader cannot test guesses) |
| `document_extraction_line` / `_movement` | Invoice lines and statement movements in clear, for queries (not written when a payload cipher is set) | Movement descriptions and references |
| `document_extraction_order_key` / `_match` (0.2.1, three-way match) | Per invoice, purchase order and delivery note: HMAC-SHA256 (env-only `three_way_match.key_secret`, tenant-bound) of the normalised purchase order number, so a table reader cannot test guessed numbers; per proposal: the two ids and types, the decision and its date, issue codes and line positions (no value, no reviewer id: who decided is in the audit trail) | None (deleted with the document and when its data is purged) |
| `document_extract_usage` | Tenant, UTC day, remote calls and pages | None |

**Card numbers** are never stored (Q-DX2-11): every Luhn-valid run of 13 to 19 digits in any field of any document
type keeps its last four digits only, before the payload, the query rows, exports, logs and the text handed to the next
engine see it (`Domain\Support\PanMasker`; valid IBANs and other identifiers are left alone). Rows written by 0.1 are
masked when read; `nowo:document-extract:mask-cards` (0.2.1) rewrites their stored JSON and line / movement rows
masked once, batched and safe while the application runs (the line and movement texts are rebuilt from the masked
JSON, so a card number cut by their 500-character limit is masked too). A card number followed by an expiry date, a CVV, an amount or a date (`4111 1111 1111 1111 12/26`,
`4111111111111111 0526`) is masked too: each chain of digit groups is scanned for the longest 13 to 19-digit window of
whole groups that passes the Luhn check. When the card and the group after it pass together (one time in ten), both
are masked as one number and the last four shown are not the card's.

Unicode spellings are read as ASCII before the scan: decimal digits of any script (full-width `４１１１…`, Arabic-Indic
`٤١١١…`, Devanagari and the other `\p{Nd}` digits) and dashes between two digits (en dash, em dash, minus sign,
non-breaking hyphen and the other dash punctuation; a dash after a word, as in `VISA–4111 …`, is kept and does
not glue the number to the word, so the number is masked; only the ASCII hyphen glues a reference such as
`INV-4111…`). So `4111–1111–1111–1111` (4-4-4-4, also 4-4-4-4-3 and the other whole-group layouts) is
masked like `4111-1111-1111-1111`. A text in which a card number was masked is stored with those digits and dashes in
ASCII; a text without a card number is stored as it was.

Rows written by 0.1 are masked **when read** (pages, API, exports, erasure exports), but the stored JSON and the
`_line` / `_movement` query rows keep the digits until the document is next written. A host that queries those
tables directly, or wants the digits gone, must wait for the rewrite command planned for 0.2.1 (ROADMAP) or rewrite
the documents itself.

Deliberately **left unmasked** (they are not card numbers, or cannot be told from identifiers):

- digits glued to a letter, `_`, `/`, `.`, `,` or a hyphen after a letter or digit: invoice numbers, references and
  end-to-end ids such as `INV-4111…`, `REF_…`, `2026-4111…`, and the integer part of a decimal;
- a window that is only part of a longer chain of digits and does not start with 2 to 6 (card industries of ISO/IEC
  7812): account numbers, dates and references written next to other digits; an airline card (starting with 1)
  written right next to other digits stays as it is;
- card numbers written with other separators (dots, slashes, two spaces, line breaks inside the number) or as a
  single run of more than 19 digits;
- card numbers glued to letters, including OCR that lost a space (`VISA4111111111111111`) and `Nº4111…` (`º` is a
  letter): they cannot be told from references;
- any part of a valid IBAN; BICs and CUPS hold letters and are never read as cards.

The uploaded **source file** is kept as uploaded until the source purge: restrict who may view it.

The **utility bill supply address** (usually the customer's home) is shown on the review page and in JSON results but
left out of CSV exports unless `export.include_address` is on (Q-DX2-12).

Host record **labels** (company or person names) are never stored: `SubjectAccessInterface::label()` renders them at
view time and can hide records the viewer may not see.

## What is never stored or logged

- Document text, prompts and model answers are not logged. Logs, exception messages, events and audit entries carry
  ids, statuses, engine names, reason codes and counts only. Corrections are audited by field name, not value.
- The client's file name is not kept; the stored path is derived from the tenant hash and the document id.
- OpenTelemetry is off in the Claude client, so no content reaches traces.
- The local vision model engine logs nothing; its failures carry static reason codes, and the HTTP client's own
  exceptions (which may echo the URL or headers) are never kept.

## Retention

| Data | Kept until | Setting (per tenant through the provider port) |
| --- | --- | --- |
| Source file | `retention.days` (default 90, 1..3 650) after the review decision or the failure | `retention_days` |
| Source file and extracted data of a document never reviewed | `retention.pending_days` (default 180, 1..3 650) after it reached review; it then ends `failed` (`review_expired`) | `pending_retention_days` |
| Extracted data of an `approved` document | Kept (`0`) by default | `retention.data_days.approved` |
| Extracted data of a `rejected` document | 90 days after the decision | `retention.data_days.rejected` |
| Extracted data of a `failed` document | 90 days after the failure | `retention.data_days.failed` |
| Idempotency key | 24 hours | fixed |
| Daily usage counters | Not purged by the bundle (no personal data) | — |

`nowo:document-extract:maintain` deletes the source files and purges the extracted data that are due. A data purge
empties `payload`, `issues`, `field_confidence`, `party_matches` and the line, movement and party-key rows, and keeps a
**tombstone**: the row with its ids, type, status, subject links and dates, and `data_purged_at`, for the audit trail.

Notes:

- The purge dates are fixed when the document is decided (or fails), from the settings at that moment. A later change
  of the settings is not retroactive.
- Documents still waiting for review have no purge date. Decide or erase them.
- Approved data is kept by default because hosts usually book it (accounting retention). Set
  `retention.data_days.approved` when your own records are the copy of reference.

## Data-subject requests

`PersonalData` (and `nowo:document-extract:personal-data <scope> [value] [--erase] [--tenant] [--by]`):

| Scope | Export | Erase |
| --- | --- | --- |
| `actor` (uploader or reviewer id; `--tenant`, or every tenant with `--all-tenants`) | The documents they uploaded or reviewed: ids, tenant, type, status, dates | Their id is replaced by `erased` on every document (each change audited; an erased uploader's retry key goes too); the business documents stay. Erasure reads metadata only, so documents whose data cannot be decrypted are covered |
| `subject` (`type:id`, a host record) | Its documents with their extracted data | Documents linked only to it are deleted; it is unlinked from the others and dropped from the party candidates of every document of the tenant (linked or not; a document whose data cannot be decrypted loses all its candidates) |
| `party` (tax id, IBAN or e-mail of a person who is not a host record) | The documents whose parties carry that key, with their extracted data | Not by party: erase the documents found |
| `document` (id) | — (export through its subject or party) | The document, its rows, links and source file are deleted; for a Norma 43 file split into one document per account (`split_group`), every part of the file goes with it |
| `tenant` (organisation deletion) | — | Every document of the tenant |

A subject export of a split Norma 43 file lists every part (the accounts share the file, the uploader and the links).

Erasure deletes the row (no tombstone), its child rows and the source file, dispatches `DocumentErased` (tenant, id,
type, subjects, reason) after the commit so hosts drop their own links and notifications, and is audited. Erasures
run in bounded batches of 500 (one transaction per document write) until nothing matches; a batch where every row
lost a race to a concurrent change is retried up to 3 times, then the call returns an `ErasureResult` with the rows
that remain (`isComplete()` false) and the command exits with a failure: run it again.

Party search (only with `party_keys.enabled`; refused otherwise) keys the value the operator types with the same
normalisation (upper-case alphanumerics for tax ids and IBANs, lower-case e-mail) and the current and previous
secrets, so formatting differences and a rotation do not matter.

## Remote processors

- Remote engines are off unless the env-only kill switch is on **and** the tenant opted in **and** the caps allow it.
  The host's tenant policy is where consent and the processor acknowledgement are recorded.
- Engines whose terms allow training on submitted data are not offered.
- Each engine states its data **region** and **retention** (`engines.anthropic.region`, `engines.anthropic.retention`
  for the Claude engine; a host engine answers per tenant). The values used are stored on each extraction, so the
  host can tell a data subject where their document was processed.
- The Claude engine sends only the document (PDF or image), the type's extraction instructions and JSON schema, and a
  fixed system prompt: no uploader id, no tenant id, no host record. The usage event (tokens, pages, cost) carries no content.
- The local vision model engine (`engines.openai_compatible`, 0.2) sends the document as page images (PDF pages
  rendered to PNG; JPEG, PNG and WebP as they are), the type's instructions and JSON schema, and a fixed system
  prompt, to the host's own endpoint: no uploader id, no tenant id, no host record, no text read by an earlier engine.
  It is gated like every remote engine (kill switch, tenant opt-in, page cap; the budget unless `count_in_budget:
  false`) because a self-hosted model on another machine is still a **transfer** of the document to that machine and
  whoever operates it. State where it runs and what it keeps in `engines.openai_compatible.region` and `retention`;
  they are stored on each extraction like the Claude engine's.
- What a provider keeps is governed by the host's agreement with it, not by this bundle; erasure in the bundle does not
  reach the provider.

## Encryption at rest

- Optional `PayloadCipherInterface` (`storage.payload_cipher`, off by default): `payload`, `issues`,
  `field_confidence` and `party_matches` are encrypted per tenant. The line and movement tables are then not written
  (they would hold the same data in clear). Party keys stay keyed hashes, so party search keeps working.
- The cipher receives the tenant and the extraction id and must bind both as authenticated associated data, so a
  ciphertext copied to another row or tenant does not decrypt. A row that cannot be decrypted (wrong or rotated key,
  tampering) is refused with an error and logged (id and exception class only); it is never read as empty, so no
  later write can overwrite the stored data.
- The bundle ships no cipher: alias one over your encryption service.
- Source files are **not** encrypted by the bundle: they are stored as uploaded. Encrypt them through your own
  `SourceFileStoreInterface` (for example over your storage bundle) or an encrypted volume.

## Automated decisions

Auto-approval (`auto_approval`, off by default) approves some documents without a person (Q-DX2-7). It decides on
the extracted document, not on a person, but its result may feed the host's accounting. If an approval can produce
legal or similarly significant effects on someone (GDPR Art. 22), the host must have a lawful basis, inform the people
concerned and let them obtain human review. The bundle helps with that: each automatic approval is stored with
`decided_automatically`, audited as `approve` / `automatic` with the engine and confidence, flagged on
`DocumentApproved`, and can be reopened for human review within `auto_approval.reopen_hours`
(`DocumentReopened`). HEIC / HEIF conversion (`engines.heic`) works on a private PNG copy that is removed after the
engines ran; the copy is not stored.

## Events and the audit trail

- Events carry ids, tenant, type, status, subject references and counts, never extracted values.
- Audit entries name the actor, the tenant, the document and the outcome. An actor erasure does not rewrite audit
  entries already written to the host's audit log; handle them with the host's audit retention.

## Host checklist

- [ ] Tell users which documents are processed, by which engines, in which regions.
- [ ] Record tenant consent for remote engines in your tenant policy; keep the kill switch env-only.
- [ ] Set retention for sources and for rejected / failed / approved data to match your records policy.
- [ ] Schedule `nowo:document-extract:maintain`.
- [ ] Wire your data-subject process to `PersonalData` (actor, subject, party, document, tenant) and listen to
      `DocumentErased`.
- [ ] Alias a payload cipher if extracted data must be encrypted at rest.
- [ ] Before turning auto-approval on, check the GDPR Art. 22 duties above and keep `auto_approval.tenants` and
      `max_total` narrow.
