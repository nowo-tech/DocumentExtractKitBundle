# REST API

The bundle ships a versioned REST API (0.2.0) under `<api.path_prefix>/document-extract/v1` (default
`/api/document-extract/v1`). It covers the review workflow without the pages: upload, list, status, typed result,
corrections, approve / reject and links to host records. It does not serve the source file (use the review page for
that). The machine-readable contract is [openapi/v1.yaml](openapi/v1.yaml) (OpenAPI 3.1).

## Table of contents

- [Enable it](#enable-it)
- [Authentication and CSRF](#authentication-and-csrf)
- [Access, tenants, audit and limits](#access-tenants-audit-and-limits)
- [Versions, ETag and If-Match](#versions-etag-and-if-match)
- [Errors](#errors)
- [Endpoints](#endpoints)
  - [Upload a document](#upload-a-document)
  - [List documents](#list-documents)
  - [Read the status](#read-the-status)
  - [Read the result](#read-the-result)
  - [Correct fields and rows](#correct-fields-and-rows)
  - [Approve or reject](#approve-or-reject)
  - [Reopen an automatic approval](#reopen-an-automatic-approval)
  - [Link or unlink a host record](#link-or-unlink-a-host-record)
  - [Three-way match proposals](#three-way-match-proposals)
- [A full review from a script](#a-full-review-from-a-script)
- [Worker mode](#worker-mode)

## Enable it

```yaml
# config/packages/nowo_document_extract_kit.yaml
nowo_document_extract_kit:
    api:
        enabled: true
        path_prefix: /api                    # host API prefix; routes at /api/document-extract/v1
        require_authorization_header: true   # 401 without Authorization (default)
        allowed_auth_schemes: [Bearer]       # 401 for any other Authorization scheme (default)
        rate_limiter: limiter.document_extract_api   # optional, a framework.rate_limiter factory
        per_page: 50                         # list page size, 1..200
```

```yaml
# config/routes/nowo_document_extract_kit_api.yaml
nowo_document_extract_kit_api:
    resource: .
    type: nowo_document_extract_kit_api
```

The API needs SecurityBundle (unless `security.allow_unauthenticated`, demos only). It reuses `security.*` (roles or
your access checker), `tenant.*`, `subject_access`, `intake.*` and `audit.*`: nothing is configured twice. The routes
are named `nowo_document_extract_kit_api_<list|create|show|patch|result|approve|reject|reopen|link|unlink>` and are stateless
(`_stateless`).

The container parameter `nowo_document_extract_kit.api_prefix` holds the full path (`/api/document-extract/v1`), so
`security.yaml` can follow the configuration:

```yaml
# config/packages/security.yaml
security:
    firewalls:
        document_extract_api:
            pattern: '^%nowo_document_extract_kit.api_prefix%/'
            stateless: true
            # your Bearer-token authenticator: an API-token bundle, OAuth, access_token…
            access_token:
                token_handler: App\Security\ApiTokenHandler
    access_control:
        - { path: '^%nowo_document_extract_kit.api_prefix%/', roles: ROLE_ADMIN }
```

A rate limiter, when you want one:

```yaml
# config/packages/framework.yaml
framework:
    rate_limiter:
        document_extract_api:
            policy: sliding_window
            limit: 600
            interval: '1 hour'
```

## Authentication and CSRF

The bundle never reads tokens itself: the host firewall authenticates the request and the bundle asks
`ActorResolverInterface` who the actor is. Two rules keep a browser session out:

- With `api.require_authorization_header: true` (default) a request without an `Authorization` header answers `401`
  before anything else. A cross-site HTML form (multipart upload, approve) can ride a session cookie but cannot set
  that header, so the API cannot be driven by cross-site request forgery.
- The fence assumes **Bearer-style credentials**: a token the client sends itself and that the browser never attaches
  on its own (API tokens, OAuth access tokens). Browsers do attach cached HTTP Basic and Digest credentials, and
  Negotiate / Kerberos / NTLM (integrated Windows authentication), to cross-site form posts, so with such a firewall
  the header is present and a forged upload would get through. `api.allowed_auth_schemes` (default `[Bearer]`) lists
  the schemes the `Authorization` header may use; any other scheme answers `401`, whatever the firewall decided. Do
  not add `Basic`, `Digest`, `Negotiate` or `NTLM`, and do not serve the prefix to browsers through such a firewall. A
  custom token scheme (`ApiKey`, `Token`) may be added.
- Declare the API firewall `stateless: true` and do not allow credentialed CORS on the prefix
  (`Access-Control-Allow-Credentials`): CORS is the host's.

An authenticated firewall that still yields no actor (an anonymous token) also answers `401`.

## Access, tenants, audit and limits

Every call takes the same path as the review pages:

| Step | Refusal |
| --- | --- |
| `Authorization` header present (when required) | `401 unauthorized` |
| Actor resolved | `401 unauthorized` |
| Tenant resolved (`TenantResolverInterface`) | `404 DOCX_002` |
| `AccessCheckerInterface::can(actor, tenant, action)` (`view`, `upload`, `review`, `approve`, `link`) | `403 DOCX_008` (audited) |
| Host rate limiter, key tenant + actor (`api.rate_limiter`) | `429 rate_limited` + `Retry-After` (audited) |
| The document is in the tenant and the actor may view it | `404 DOCX_002` (its existence is not revealed) |
| The actor may do the action on that document | `403 DOCX_008` (audited) |

Then the same Application services as the pages run (`IntakeService`, `ReviewService`), so uploads, corrections,
decisions and links are audited, versioned and limited exactly as in the UI: the upload size and page limits are
`intake.max_bytes` / `max_pages` per tenant, the subject links go through `SubjectAccessInterface::canLink()`, linked
records are labelled for the caller and hidden when the host returns no label. The list filters by tenant in SQL, then
asks the access checker about every row, so a page may hold fewer items than `limit`.

## Versions, ETag and If-Match

Every extraction has a version; answers about one carry `ETag: "v<version>"`. Corrections, approve / reject and link
/ unlink need `If-Match` with the ETag you read:

- no `If-Match` (or anything but `"v<n>"`, `*` included) → `428 precondition_required`;
- a version that is no longer current (another reviewer, a re-run) → `409 DOCX_003`: read the document again.

A database lock conflict that outlived the retries answers `409 CONFLICT_001` with `Retry-After` (nothing was saved,
retry) or `409 CONFLICT_002` (part of the change was saved; read the document again), with `X-Conflict-Code`.

## Errors

Errors are `application/problem+json` (RFC 9457). `detail` is a fixed sentence per code; no answer quotes a value of
the request or of the document, a file name, a key or an internal message.

```json
{
    "type": "about:blank",
    "title": "Conflict",
    "status": 409,
    "code": "DOCX_001",
    "detail": "The document was refused at intake.",
    "reason": "idempotency_conflict"
}
```

| Status | `code` | When |
| --- | --- | --- |
| 400 | `invalid_request` | Malformed query, JSON body or member types; an unknown cursor |
| 401 | `unauthorized` | No `Authorization` header, or no actor |
| 403 | `DOCX_008` | The access checker refused the action (or an unlink of a record you may not link) |
| 404 | `DOCX_002` | No tenant, an unknown id, or a document you may not view |
| 404 | `DOCX_007` | An unknown CSV table |
| 409 | `DOCX_003` | Stale `If-Match`, or the document is not in a state for the action (decided, no result yet) |
| 409 | `DOCX_001` + `reason: idempotency_conflict` | The `Idempotency-Key` was used for another file, type or set of records |
| 409 | `CONFLICT_001` / `CONFLICT_002` | Database lock conflict (see above) |
| 413 | `DOCX_001` + `reason: size` | Upload above `intake.max_bytes` |
| 413 | `too_large` | JSON body above 64 KiB |
| 415 | `DOCX_001` + `reason: type` / `converter` | A media type the bundle does not take in (sniffed from the bytes) |
| 415 | `unsupported_media_type` | A JSON endpoint called without `application/json` / `application/merge-patch+json` |
| 422 | `DOCX_001` + `reason` | Any other intake refusal (`empty`, `pages`, `infected`, `scan_failed`, `document_type`, `subject`, `idempotency_key`, `pdf_unreadable`, `pdf_inspector_missing`, `storage`) |
| 422 | `DOCX_004` | A correction that does not fit the document type, or a record that may not be linked |
| 428 | `precondition_required` | A write without a valid `If-Match` |
| 429 | `rate_limited` | The host rate limiter refused the request (`Retry-After` in seconds) |

## Endpoints

Every answer carries `Cache-Control: no-store, private` and `X-Content-Type-Options: nosniff`. Examples use
`$API=https://app.example.com/api/document-extract/v1` and a bearer token in `$TOKEN`.

### Upload a document

`POST /documents` — multipart fields `file`, `type` (a registered document type) and optional `subjects[]` as
`<type>:<id>`; optional header `Idempotency-Key` (`[A-Za-z0-9._:-]{1,64}`).

```bash
curl -sS -X POST "$API/documents" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Idempotency-Key: upload-2026-12-20-0001" \
  -F type=invoice -F "subjects[]=supplier:42" -F file=@invoice.pdf
```

```http
HTTP/1.1 202 Accepted
Location: /api/document-extract/v1/documents/01936f2a-1c3d-7000-8000-000000000001
ETag: "v1"
Content-Type: application/json

{"id":"01936f2a-1c3d-7000-8000-000000000001","status":"queued","version":1}
```

- A retry with the same key, by the same actor in the same tenant within 24 hours, and the **same request** (file
  SHA-256, type and records) returns the first extraction with `200`. The same key with another file, type or set of
  records answers `409 DOCX_001 idempotency_conflict`, so a client bug never gets another document back.
- With `intake.reuse_duplicates`, an upload of a file you already uploaded for the same records also answers `200`
  with the earlier extraction.
- A `Content-Length` above `intake.max_bytes` + 64 KiB answers `413` before the file is looked at. PHP has already
  read and parsed the body by then (the multipart upload into a temporary file, a JSON body into memory), and a
  chunked request has no `Content-Length` at all, so the real caps are in front of the bundle. Set them for the API
  prefix: PHP `post_max_size` and `upload_max_filesize` at least `intake.max_bytes` + 64 KiB (and no more than you
  accept), and the request body limit of the web server or proxy in front of PHP to the same value.

### List documents

`GET /documents` — newest first, keyset paged. Query: `status` (one or several, comma separated), `type`, `from` /
`to` (inclusive; `YYYY-MM-DD` in UTC or an RFC 3339 time), `limit` (1..`api.per_page`), `cursor`.

```bash
curl -sS "$API/documents?status=pending_review&type=invoice&from=2026-12-01&limit=20" -H "Authorization: Bearer $TOKEN"
```

```json
{
    "items": [
        {"id": "01936f2a-1c3d-7000-8000-000000000003", "status": "pending_review"},
        {"id": "01936f2a-1c3d-7000-8000-000000000001", "status": "pending_review"}
    ],
    "next_cursor": "MjAyNi0xMi0yMCAwOTowMDowMHwwMTkzNmYyYS0xYzNkLTcwMDAtODAwMC0wMDAwMDAwMDAwMDE"
}
```

Pass `next_cursor` as `cursor` for the next page; `null` means the end. The cursor is opaque: do not build it.

### Read the status

`GET /documents/{id}`

```json
{
    "id": "01936f2a-1c3d-7000-8000-000000000001",
    "document_type": "invoice",
    "status": "pending_review",
    "version": 3,
    "confidence": 0.912,
    "engine": "pdf_text",
    "failure": null,
    "issues": [{"code": "TOTAL_MISMATCH", "field": "total", "severity": "error"}],
    "subjects": [{"type": "supplier", "id": "42", "label": "Acme Supplies"}],
    "duplicate_of": null,
    "split_group": null,
    "split_part": null,
    "decided_automatically": false,
    "reopen_until": null,
    "data_purged": false,
    "created_at": "2026-12-20T09:00:00+00:00",
    "updated_at": "2026-12-20T09:00:41+00:00",
    "reviewed_at": null
}
```

`duplicate_of` names an earlier extraction of the same file only when you may view it. A Norma 43 file with several
accounts gives one document per account: they share `split_group` (the first part's id) and number themselves with
`split_part` (1, 2, …); the other parts are listed with `GET /documents` (each is `pending_review` from the start).
Like `duplicate_of`, `split_group` is null when you may not view the first part.
`decided_automatically` is true for an approval made by `auto_approval`; `reopen_until` is the end of its reopen window
(null when it cannot be reopened). `ETag: "v3"` comes with it.

### Read the result

`GET /documents/{id}/result` — the typed result of an extraction pending review or approved (else `409 DOCX_003`).

```bash
curl -sS "$API/documents/$ID/result" -H "Authorization: Bearer $TOKEN"
```

```json
{
    "id": "01936f2a-1c3d-7000-8000-000000000001",
    "document_type": "invoice",
    "schema_version": 1,
    "status": "pending_review",
    "version": 3,
    "data": {"number": "F-1", "issue_date": "2026-12-18", "currency": "EUR", "total": "15.00", "lines": []},
    "field_confidence": {"total": 0.5, "number": 1.0}
}
```

`data` is the canonical payload of the document type (the same shape as `data` in the JSON export). With
`Accept: text/csv` you get one CSV table of the document in the tenant's CSV dialect, with the same formula-injection
quoting as the exports: `?table=header` (default), `lines`, `taxes`, `movements`… (the tables of the type; another
name answers `404 DOCX_007`).

```bash
curl -sS "$API/documents/$ID/result?table=lines" -H "Authorization: Bearer $TOKEN" -H "Accept: text/csv"
```

### Correct fields and rows

`PATCH /documents/{id}` with `If-Match` and a JSON object holding **exactly one** member; each request is one versioned
write, so the answer's `ETag` is the version for the next one.

`fields` is a JSON Merge Patch of editable paths: nested objects join their keys with dots, a row is addressed by its
index as an object key, values are strings, integers or `null` (clear). JSON lists are refused; use the row operations.

```bash
curl -sS -X PATCH "$API/documents/$ID" \
  -H "Authorization: Bearer $TOKEN" -H 'If-Match: "v3"' \
  -H "Content-Type: application/merge-patch+json" \
  -d '{"fields": {"total": "15.00", "issuer": {"name": "Acme Supplies"}, "lines": {"0": {"amount": "10.00"}}}}'
```

Row operations on the lists a type opens to editing (invoice and receipt `lines` and `taxes`, bank statement
`movements`):

```json
{"add":    {"collection": "lines", "values": {"description": "Travel", "amount": "5.00"}, "position": 1}}
{"edit":   {"collection": "lines", "index": 0, "values": {"amount": "10.00"}, "position": 2}}
{"remove": {"collection": "lines", "index": 1}}
```

`position` is optional (add: at the end; edit: stays). These call `ReviewService::correct()`, `addRow()`, `editRow()`
and `removeRow()` with the version of `If-Match`: the whole payload is normalised and validated again, corrected
fields get confidence 1, the audit records field names or row counts (never values) and `DocumentCorrected` follows
the commit. The answer is the status (`200`) with the new `ETag`.

### Approve or reject

```bash
curl -sS -X POST "$API/documents/$ID/approve" -H "Authorization: Bearer $TOKEN" -H 'If-Match: "v4"'
curl -sS -X POST "$API/documents/$ID/reject"  -H "Authorization: Bearer $TOKEN" -H 'If-Match: "v4"'
```

`200` with the decided status and `ETag: "v5"`; `DocumentApproved` / `DocumentRejected` follow the commit. A decided
document answers `409 DOCX_003`.

### Reopen an automatic approval

```bash
curl -sS -X POST "$API/documents/$ID/reopen" -H "Authorization: Bearer $TOKEN" -H 'If-Match: "v4"'
```

Only an approval made by `auto_approval` and only before its `reopen_until` (`auto_approval.reopen_hours`, default 72):
the document goes back to `pending_review` (`200`, new `ETag`), the reopen is audited and `DocumentReopened` follows
the commit. Access `approve`. A manual decision, a closed window or another status answers `422 DOCX_004` (audited as
a denied `reopen`); another version answers `409 DOCX_003`.

### Link or unlink a host record

```bash
curl -sS -X POST "$API/documents/$ID/subjects" -H "Authorization: Bearer $TOKEN" -H 'If-Match: "v5"' \
  -H "Content-Type: application/json" -d '{"type": "supplier", "id": "42"}'
curl -sS -X DELETE "$API/documents/$ID/subjects" -H "Authorization: Bearer $TOKEN" -H 'If-Match: "v6"' \
  -H "Content-Type: application/json" -d '{"type": "supplier", "id": "42"}'
```

Linking a record you may not link answers `422 DOCX_004`; unlinking one answers `403 DOCX_008`. Linking a linked
record or unlinking one that is not linked changes nothing (same version).

### Three-way match proposals

With `three_way_match.enabled` (0.2.1, see [CONFIGURATION.md](CONFIGURATION.md#three-way-match)):

```bash
curl -sS "$API/documents/$ID/matches" -H "Authorization: Bearer $TOKEN"
curl -sS -X POST "$API/documents/$ID/matches/$ORDER_ID/confirm" -H "Authorization: Bearer $TOKEN" -H 'If-Match: "v2"'
curl -sS -X POST "$API/documents/$ID/matches/$NOTE_ID/reject"   -H "Authorization: Bearer $TOKEN" -H 'If-Match: "v2"'
```

```json
{
  "id": "0193…",
  "version": 2,
  "matches": [
    {
      "related_id": "0193…",
      "related_type": "purchase_order",
      "decision": "proposed",
      "decided_at": null,
      "issues": [{ "code": "price_mismatch", "line": 0, "related_line": 0 }]
    }
  ]
}
```

The list holds only proposals of the caller's tenant whose other document the caller may view (access `view`; an empty
list while the three-way match is off). `line` is the 0-based line of this document, `related_line` that of the other
one; issues never carry values. Answering needs `review` on the document and `view` on the other one; `If-Match` is
the version of `{id}`, which the answer does not raise. A hidden or missing document, a pair that is not proposed and
the switch off answer `404 DOCX_002`. A confirmed or rejected proposal approves, changes or links nothing; it is
audited as `match` with the other id and the decision. A rejected delivery note no longer counts as delivered for the
order and the invoice.

A decision applies to the pair, seen from both documents: a reviewer of the delivery note who rejects (note, invoice)
changes the invoice's issues too. Since the version is not raised, two callers deciding the same pair at once are
last-writer-wins. The issues sum the deliveries of the whole group, including delivery notes the caller may not view.
`too_many_lines` (no line positions) means one of the two documents has more than `three_way_match.max_lines` lines
and the pair was not compared line by line.

## A full review from a script

```python
import time

import requests

api = "https://app.example.com/api/document-extract/v1"
auth = {"Authorization": "Bearer " + token}

with open("invoice.pdf", "rb") as f:
    r = requests.post(api + "/documents", headers={**auth, "Idempotency-Key": "inv-0001"},
                      data={"type": "invoice"}, files={"file": f})
doc = r.json()["id"]

# poll until the extraction waits for review
status = requests.get(api + "/documents/" + doc, headers=auth)
while status.json()["status"] in ("queued", "deferred", "processing"):
    time.sleep(5)
    status = requests.get(api + "/documents/" + doc, headers=auth)

etag = status.headers["ETag"]
r = requests.patch(api + "/documents/" + doc, headers={**auth, "If-Match": etag},
                   json={"fields": {"total": "15.00"}})
r = requests.post(api + "/documents/" + doc + "/approve", headers={**auth, "If-Match": r.headers["ETag"]})
assert r.json()["status"] == "approved"
```

## Worker mode

The API controller, the presenter and the options are stateless: actor, tenant, version and rate-limit key are read
from each request, the rate-limiter state lives in the host's storage. The worker test runs API requests of several
tenants and actors on one kernel without a reset ([FRANKENPHP-WORKER-AUDIT](FRANKENPHP-WORKER-AUDIT.md)).
