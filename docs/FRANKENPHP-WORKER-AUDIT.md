# FrankenPHP worker audit (`resetKernel = false`)

## Table of contents

- [Scope](#scope)
- [Findings](#findings)
- [No memo, no ResetInterface](#no-memo-no-resetinterface)
- [Igor findings](#igor-findings)
- [Worker tests](#worker-tests)
- [Static analysis](#static-analysis)
- [Host rules](#host-rules)

Audited revision: 0.1.0 (pre-release, `[Unreleased]`).

## Scope

FrankenPHP worker mode with the kernel booted once, kept alive and **not reset** between requests (the
`services_resetter` is not relied on). Every bundle service must give the same answer to the next request, the next
user and the next tenant. The precondition is the kernel kept alive; `FRANKENPHP_RESET_KERNEL=false` (or an
equivalent runtime option) is only how a host gets there. Messenger workers are long-running processes too and follow
the same rules.

## Findings

| Area | Finding | Status |
| --- | --- | --- |
| Services | Application services, stores, guards, the controller, OCR / PDF / Claude engines and the Messenger handler are `final readonly` and hold configuration and collaborators only. Classes that extend a framework or bundle base class (commands, form types, the route loader, the bank-file parsers) have no property written after construction (the CSV parser's mappings are `readonly`) | ✅ |
| Per-request data | Tenant, actor and document travel as arguments (`TenantId`, `ActorId`, `ExtractionInput`, messages carrying the id only); nothing is kept between calls | ✅ |
| Actor and tenant | Read from the token storage and the tenant resolver on every call (`SecurityActorResolver`, `DocumentExtractGuard`) | ✅ |
| Settings | `Settings` asks the provider port on every call and clamps the answer; env-only switches are fixed for the container's life | ✅ |
| Secrets | The Anthropic SDK client is built per call with the key given explicitly; no key is cached in a service | ✅ |
| Local vision model engine | `OpenAiCompatibleExtractor` and `OpenAiCompatibleClient` are `final readonly`; the model and the key are read per call (a rotated key is used by the next call: worker test), the outbound URL guard decides per call (its factory builds a fresh guard), HTTP options and the DNS pin are per request, page images live in a private directory removed in `finally` | ✅ |
| Files | Source streams are closed in `finally`; scratch copies are removed in `finally`; OCR work files live in a private temporary directory per call | ✅ |
| Entity managers | Never persisted, flushed, cleared or reset by the bundle (DBAL writes; the write unit's registry holds no entity manager) | ✅ |
| Static state | No static properties holding data; constants only | ✅ |
| `exit` / `die` | None in `src/` | ✅ |

## No memo, no ResetInterface

The bundle keeps no per-process cache of settings, secrets, schemas or clients: every value is read when it is needed.
There is therefore no service that implements `ResetInterface` and no `kernel.reset` tag, and correctness never
depends on a reset.

## Igor findings

`composer igor` / `make igor` runs Igor over `src/` (configuration `igor.json`; `src/Testing`, tests, demos and
vendors excluded). Each finding it reports is accepted with an inline `// @igor-ignore - <reason>` comment on the line above it (no baseline file):

| File | Finding | Reason |
| --- | --- | --- |
| `src/Application/ExtractionPipeline.php` | Mutation on an injected dependency (`$this->scratch`) | `ScratchFilesInterface::remove()` deletes a temporary file on disk; the service holds no per-request state |
| `src/Application/Maintenance.php` | Mutation on an injected dependency (`$this->store`) | `clearIdempotencyKeys()` is a database write through the stateless store; nothing is kept in memory |
| `src/Application/PersonalData.php` | Closure capturing local state passed to a shared service | `WriteRunnerInterface::write()` runs the closure once inside a transaction and never keeps it |
| `src/Infrastructure/Dbal/DbalBudgetGuard.php` | Closure capturing local state passed to a shared service | Same: the write runner runs the closure once and never keeps it |
| `src/Infrastructure/Symfony/Controller/DocumentExtractApiController.php` (×2) | Mutation on an injected dependency (`$this->review`) | `ReviewService::addRow()` / `removeRow()` write the next version through the stateless store; nothing is kept in memory (the same calls as the review pages) |

A new finding fails the gate. Add an inline `@igor-ignore` only with a reason that shows no state survives the call.

## Worker tests

`tests/Integration/Worker/WorkerModeTest` boots one kernel with the review pages on and calls the HTTP kernel directly
(no services reset between requests), with HTTP Basic users and a test tenant resolver:

| Test | What it proves |
| --- | --- |
| `requestsOnOneKernelDoNotLeakActorsOrTenants` | Two users in two tenants alternate on one kernel: each list shows only its tenant's documents, another tenant's document answers 404, a request without a tenant answers 404 and an anonymous one 401 (nothing left over from the previous request), and source-view audit entries name the right actor and tenant |
| `apiRequestsOnOneKernelKeepNeitherActorNorTenantNorVersion` | REST API requests of two users in two tenants alternate on one kernel: each list holds only its tenant's documents, another tenant's id answers 404, the ETag is the document's own version, and a request without credentials or tenant answers 401 / 404 |
| `memoryStaysFlatOverManyRequests` | Without debug, 100 review-page requests alternating two users after a 20-request warm-up grow memory by less than 512 KiB |

They run in `make test` and in CI.

## Static analysis

- PHPStan level max with the `nowo-tech/phpstan-frankenphp` rulesets (`make phpstan`, CI job "PHPStan").
- Igor as above (`make igor`, part of `make release-check`).
- Deptrac keeps the domain free of framework types (`make deptrac`).

## Host rules

- Host engines, document types, resolvers, checkers, guards and stores are services of your application: keep them
  stateless, or reset what they cache. Carry tenant and actor through the arguments the ports give you.
- A host config provider that memoises per-tenant values must key the memo by tenant and reset it between requests,
  or not memoise secrets at all.
- If your application bypasses the services resetter, clearing your own entity managers between requests stays your
  job; this bundle never touches them.
- Run extraction on Messenger workers (`messenger.enabled`), not in web workers: OCR and remote calls can take
  minutes.
