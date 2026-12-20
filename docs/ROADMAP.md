# Roadmap

## Table of contents

- [0.1.0 (current)](#010-current)
- [0.2.0](#020)
- [0.2.1](#021)
- [0.3.0](#030)
- [Later](#later)
- [Never](#never)

Plans may change; the CHANGELOG records what shipped. Each 0.x minor is tagged after its own security audit.

## 0.1.0 (current)

Core pipeline, bank-file parsers (Norma 43, CAMT.053, OFX, CSV mappings), PDF text, Tesseract OCR, the Claude engine
(opt-in), host engines, receipt / invoice / bank statement types, deterministic validation, review UI, JSON and CSV
export, events, Messenger, budget guard, maintenance, GDPR hooks, audit, optional payload encryption. See
[CHANGELOG.md](CHANGELOG.md).

## 0.2.0

- **REST API** `/api/document-extract/v1`: upload, status, result as JSON or CSV, approve / reject, with the same
  access checks, idempotency key and audit as the UI (on the branch for 0.2.0: [API.md](API.md)).
- **Local vision LLM** over an OpenAI-compatible endpoint (for example a self-hosted model), behind an outbound URL
  guard (the private-address switch env-only; on the branch for 0.2.0:
  [CONFIGURATION.md](CONFIGURATION.md#local-vision-model-engine)).
- **Auto-approval** per tenant above a confidence threshold when no validation issue is present (off by default; on
  the branch for 0.2.0, with a reopen window: [CONFIGURATION.md](CONFIGURATION.md#auto-approval)).
- **More document types**: transfer / SEPA receipt, card statement, utility bill (on the branch for 0.2.0, with card
  number masking in every type); purchase order and delivery note moved to 0.2.1.
- **Corrections of lines and movements** in the review UI (0.1 corrects scalar fields only).
- **Norma 43 files with several accounts** (on the branch for 0.2.0: one extraction per account).
- HEIC / HEIF conversion before OCR (on the branch for 0.2.0, opt-in, external libheif under prlimit:
  [CONFIGURATION.md](CONFIGURATION.md#heic--heif-conversion)).

## 0.2.1

- **Purchase order and delivery note** types with a **three-way match** against the invoice (proposals a reviewer
  confirms or rejects, off by default; on the branch for 0.2.1: [CONFIGURATION.md](CONFIGURATION.md#three-way-match)).
- **Card-number rewrite command** (`nowo:document-extract:mask-cards`, on the branch for 0.2.1): rewrites the stored JSON and the line /
  movement query rows of documents written by 0.1, batched and versioned, so their card numbers are gone from the
  tables too (0.2.0 masks them on read only; ZNT-I1).
- **Material-field floor for auto-approval** (on the branch for 0.2.1): each type declares the fields that matter (amounts, dates, IBAN,
  counterparty) and empty ones count against the read confidence, before any OCR or model engine is recommended for
  `auto_approval.engines` (the build warning remains for host types only).

## 0.3.0

- **Azure Document Intelligence** and **Mindee** engines (free tiers that do not train on submitted data, EU region).
- **Cost reporting**: a per-tenant view over the usage events (calls, pages, tokens, cost by engine and month), and
  the real cost from providers that report it.
- **More types**: payslip, travel expenses, tax forms.
- StorageKit and DoctrineEncrypt bridges, if hosts ask for them instead of aliasing the ports.

## Later

- Mistral OCR, Google Document AI, AWS Textract and other paid engines, on demand.
- Identity documents, contracts and insurance policies, with a strong per-tenant opt-in.

## Never

- Engines whose terms allow training on submitted documents.
- Acting on what a document says: extracted data is a proposal for a person to review, never an instruction.
- Auto-creating or auto-linking host records from the parties found in a document.
