<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\ApiDocumentPresenter;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\ExportService;
use Nowo\DocumentExtractKitBundle\Application\ExtractionQueries;
use Nowo\DocumentExtractKitBundle\Application\IntakeRequest;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Application\ReviewService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Application\ThreeWayMatcher;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Exception\AccessDeniedException as DomainAccessDenied;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExportRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\InvalidReviewDataException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\StaleExtractionException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\ListCursor;
use Nowo\DocumentExtractKitBundle\Domain\Model\MatchDecision;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing\DocumentExtractRouteLoader;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DocumentExtractGuard;
use Nowo\TransactionContract\ConcurrencyConflict;
use Psr\Clock\ClockInterface;
use stdClass;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException as SecurityAccessDenied;

use function array_is_list;
use function array_key_first;
use function count;
use function ctype_digit;
use function end;
use function explode;
use function fclose;
use function fopen;
use function get_object_vars;
use function hash;
use function in_array;
use function is_int;
use function is_string;
use function json_decode;
use function max;
use function preg_match;
use function rewind;
use function str_contains;
use function stream_get_contents;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const UPLOAD_ERR_FORM_SIZE;
use const UPLOAD_ERR_INI_SIZE;

/**
 * The REST API (`<api.path_prefix>/document-extract/v1`, 0.2.0): upload, list, status, typed result (JSON or CSV),
 * corrections, approve / reject and links to host records. No source download (Q-DX2-1).
 *
 * Authentication is the host firewall's; a request without an `Authorization` header answers 401 first
 * (`api.require_authorization_header`, Q-DX2-2), so a cross-site form cannot ride a session cookie, and a header of
 * a scheme outside `api.allowed_auth_schemes` (default Bearer; a browser attaches Basic, Digest and Negotiate
 * credentials to cross-site forms on its own) answers 401 too (ZNT-L3). Then the same
 * path as the review pages: {@see DocumentExtractGuard} (no actor ⇒ 401, no tenant or a foreign id ⇒ 404, no
 * permission ⇒ 403, a document the actor may not view ⇒ 404), the host rate limiter (`api.rate_limiter`, key tenant +
 * actor ⇒ 429 + `Retry-After`), and the same Application services (one code path for audit, idempotency, versioning
 * and upload limits). Answers carry `ETag: "v<version>"`; writes need `If-Match` with it (missing ⇒ 428, stale ⇒ 409
 * `DOCX_003`). Errors are `application/problem+json` with static texts ({@see ApiProblem}), never a document value.
 * Stateless: nothing of a request stays in the controller (FrankenPHP worker mode).
 */
final readonly class DocumentExtractApiController
{
    /** Headers of every answer: personal data, never cached or sniffed. */
    public const HEADERS = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];

    /** Largest JSON body (corrections, links). */
    public const MAX_JSON_BYTES = 65536;

    /** Room for the multipart envelope and the other fields above the file size limit. */
    public const MULTIPART_SLACK = 65536;

    /** Deepest nesting of a field patch. */
    private const MAX_DEPTH = 6;

    /** Most paths in one field patch. */
    private const MAX_PATHS = 200;

    /**
     * Builds the controller.
     */
    public function __construct(
        private DocumentExtractGuard $guard,
        private ExtractionQueries $queries,
        private IntakeService $intake,
        private ReviewService $review,
        private ExportService $exports,
        private Settings $settings,
        private ApiDocumentPresenter $presenter,
        private UrlGeneratorInterface $urls,
        private Auditor $audit,
        private ClockInterface $clock,
        private ApiOptions $options = new ApiOptions(),
        private ?RateLimiterFactoryInterface $limiter = null,
        private ?ThreeWayMatcher $matcher = null,
    ) {
    }

    /**
     * `POST /documents` (multipart: `file`, `type`, `subjects[]` as `type:id`; header `Idempotency-Key`): 202 with
     * `{id, status, version}` and `Location`; 200 when an idempotent retry returns the first extraction.
     */
    public function create(Request $request): Response
    {
        return $this->run($request, DocumentAction::Upload, function (ActorId $actor, TenantId $tenant) use ($request): Response {
            $maxBytes = $this->settings->maxBytes($tenant);
            $length   = $request->headers->get('Content-Length');
            if (is_string($length) && ctype_digit($length) && (int) $length > $maxBytes + self::MULTIPART_SLACK) {
                throw new ApiProblem(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'DOCX_001', IntakeRefusedException::SIZE);
            }
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                throw new ApiProblem(Response::HTTP_UNPROCESSABLE_ENTITY, 'DOCX_001', IntakeRefusedException::EMPTY);
            }
            if (!$file->isValid()) {
                throw in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? new ApiProblem(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'DOCX_001', IntakeRefusedException::SIZE) : new ApiProblem(Response::HTTP_UNPROCESSABLE_ENTITY, 'DOCX_001', IntakeRefusedException::EMPTY);
            }
            $type    = $request->request->get('type');
            $key     = $request->headers->get('Idempotency-Key');
            $outcome = $this->intake->submit(new IntakeRequest($tenant, $actor, is_string($type) ? $type : '', $file->getPathname(), $this->uploadSubjects($request), $key));
            $doc     = $outcome->extraction;

            return $this->json($this->presenter->created($doc), $outcome->created ? Response::HTTP_ACCEPTED : Response::HTTP_OK, $doc, [
                'Location' => $this->urls->generate(DocumentExtractRouteLoader::API_PREFIX . 'show', ['id' => $doc->id->value]),
            ]);
        });
    }

    /**
     * `GET /documents?status=&type=&from=&to=&limit=&cursor=`: ids and statuses, newest first, keyset paged
     * (`next_cursor`). Filtered by tenant in SQL, then per row by the access checker (a page may hold fewer rows).
     */
    public function list(Request $request): Response
    {
        return $this->run($request, DocumentAction::View, function (ActorId $actor, TenantId $tenant) use ($request): Response {
            $type   = self::optionalQuery($request, 'type');
            $cursor = self::optionalQuery($request, 'cursor');
            $limit  = self::optionalQuery($request, 'limit');
            $after  = $cursor === null ? null : ListCursor::fromToken($cursor);
            if (($type !== null && preg_match('/\A[a-z][a-z0-9_]{0,31}\z/D', $type) !== 1)
                || ($cursor !== null && !$after instanceof ListCursor)
                || ($limit !== null && (!ctype_digit($limit) || (int) $limit < 1 || (int) $limit > $this->options->perPage))) {
                throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
            }
            $size  = $limit === null ? $this->options->perPage : (int) $limit;
            $rows  = $this->queries->after($tenant, self::statuses(self::optionalQuery($request, 'status')), $type, self::date($request, 'from', false), self::date($request, 'to', true), $size, $after);
            $items = [];
            foreach ($rows as $row) {
                if ($this->guard->may($actor, $tenant, DocumentAction::View, $row)) {
                    $items[] = $this->presenter->summary($row);
                }
            }
            $last = end($rows);

            return $this->json(['items' => $items, 'next_cursor' => $last instanceof Extraction && count($rows) === $size ? ListCursor::after($last)->token() : null]);
        });
    }

    /**
     * `GET /documents/{id}`: status, type, version, confidence, issues, engine, dates and the linked records the
     * viewer may see.
     */
    public function show(Request $request, string $id): Response
    {
        return $this->run($request, DocumentAction::View, function (ActorId $actor, TenantId $tenant) use ($id): Response {
            $doc = $this->document($actor, $tenant, $id, DocumentAction::View);

            return $this->json($this->detail($doc, $actor, $tenant), Response::HTTP_OK, $doc);
        });
    }

    /**
     * `GET /documents/{id}/result`: the typed result of an extraction pending review or approved;
     * `Accept: text/csv` gives a CSV table (`?table=`, default `header`).
     */
    public function result(Request $request, string $id): Response
    {
        return $this->run($request, DocumentAction::View, function (ActorId $actor, TenantId $tenant) use ($request, $id): Response {
            $doc  = $this->document($actor, $tenant, $id, DocumentAction::View);
            $type = $this->queries->type($doc->documentType);
            if (!in_array($doc->status, [ExtractionStatus::PendingReview, ExtractionStatus::Approved], true) || $doc->isDataPurged() || !$type instanceof DocumentTypeInterface) {
                throw new StaleExtractionException();
            }
            if (!self::wantsCsv($request)) {
                return $this->json($this->presenter->result($doc, $type), Response::HTTP_OK, $doc);
            }
            $table = self::optionalQuery($request, 'table') ?? 'header';
            $csv   = '';
            $out   = fopen('php://temp', 'w+');
            if ($out !== false) {
                $this->exports->exportOne($doc, 'csv', $out, $table);
                rewind($out);
                $csv = (string) stream_get_contents($out);
                fclose($out);
            }

            return new Response($csv, Response::HTTP_OK, [
                'Content-Type'        => $this->exports->formatter('csv')->mediaType(),
                'Content-Disposition' => 'attachment; filename="' . $this->exports->fileName($doc->documentType, 'csv', $table) . '"',
                'ETag'                => self::etag($doc),
            ] + self::HEADERS);
        });
    }

    /**
     * `PATCH /documents/{id}` (`If-Match`): one correction per request, a JSON object with exactly one member —
     * `fields` (a JSON Merge Patch of editable paths; a row is addressed by its index as an object key), `add`
     * (`{collection, values, position?}`), `edit` (`{collection, index, values, position?}`) or `remove`
     * (`{collection, index}`). 200 with the new status and ETag.
     */
    public function patch(Request $request, string $id): Response
    {
        return $this->run($request, DocumentAction::Review, function (ActorId $actor, TenantId $tenant) use ($request, $id): Response {
            $doc     = $this->document($actor, $tenant, $id, DocumentAction::Review);
            $version = self::ifMatch($request);
            $body    = self::body($request);
            $members = get_object_vars($body);
            if (count($members) !== 1) {
                throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
            }
            $op   = (string) array_key_first($members);
            $next = $this->correction($op, $members[$op], $tenant, $doc->id, $version, $actor);

            return $this->json($this->detail($next, $actor, $tenant), Response::HTTP_OK, $next);
        });
    }

    /**
     * Runs one correction of a PATCH body with the review service.
     *
     * @throws ApiProblem|InvalidReviewDataException
     */
    private function correction(string $op, mixed $args, TenantId $tenant, DocumentId $id, int $version, ActorId $actor): Extraction
    {
        if ($op === 'fields') {
            return $this->review->correct($tenant, $id, $version, $actor, self::fieldPatch($args));
        }
        if ($op === 'add') {
            $collection = self::member($args, 'collection');
            $values     = self::rowValues($args);

            // @igor-ignore - ReviewService::addRow() writes the next version through the stateless store; nothing is kept in memory.
            return $this->review->addRow($tenant, $id, $version, $actor, $collection, $values, self::position($args, 'position'));
        }
        if ($op === 'edit') {
            $collection = self::member($args, 'collection');
            $index      = self::index($args);

            return $this->review->editRow($tenant, $id, $version, $actor, $collection, $index, self::rowValues($args), self::position($args, 'position'));
        }
        if ($op === 'remove') {
            $collection = self::member($args, 'collection');

            // @igor-ignore - ReviewService::removeRow() writes the next version through the stateless store; nothing is kept in memory.
            return $this->review->removeRow($tenant, $id, $version, $actor, $collection, self::index($args));
        }

        throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
    }

    /**
     * `POST /documents/{id}/approve` (`If-Match`).
     */
    public function approve(Request $request, string $id): Response
    {
        return $this->decide($request, $id, true);
    }

    /**
     * `POST /documents/{id}/reject` (`If-Match`).
     */
    public function reject(Request $request, string $id): Response
    {
        return $this->decide($request, $id, false);
    }

    /**
     * `POST /documents/{id}/reopen` (`If-Match`): reopen an automatic approval within its window (Q-DX2-8); access
     * `approve`. A manual decision, a closed window or another status answers 422 `DOCX_004`.
     */
    public function reopen(Request $request, string $id): Response
    {
        return $this->run($request, DocumentAction::Approve, function (ActorId $actor, TenantId $tenant) use ($request, $id): Response {
            $doc  = $this->document($actor, $tenant, $id, DocumentAction::Approve);
            $next = $this->review->reopen($tenant, $doc->id, self::ifMatch($request), $actor);

            return $this->json($this->detail($next, $actor, $tenant), Response::HTTP_OK, $next);
        });
    }

    /**
     * `POST /documents/{id}/subjects` (`If-Match`, body `{type, id}`): link a host record.
     */
    public function link(Request $request, string $id): Response
    {
        return $this->relink($request, $id, true);
    }

    /**
     * `DELETE /documents/{id}/subjects` (`If-Match`, body `{type, id}`): unlink a host record.
     */
    public function unlink(Request $request, string $id): Response
    {
        return $this->relink($request, $id, false);
    }

    /**
     * `GET /documents/{id}/matches` (0.2.1): the three-way match proposals of a document, only those whose other
     * document the viewer may see (an empty list while `three_way_match.enabled` is off).
     */
    public function matches(Request $request, string $id): Response
    {
        return $this->run($request, DocumentAction::View, function (ActorId $actor, TenantId $tenant) use ($id): Response {
            $doc = $this->document($actor, $tenant, $id, DocumentAction::View);

            return $this->json($this->presenter->matches($doc, $this->visibleMatches($doc, $actor, $tenant)), Response::HTTP_OK, $doc);
        });
    }

    /**
     * `POST /documents/{id}/matches/{related}/{decision}` (`confirm` or `reject`, `If-Match` of the document, 0.2.1):
     * the reviewer's answer to a proposal. Access `review` on the document and `view` on the other one (404 otherwise,
     * and while the three-way match is off). Answers the proposals of the document.
     */
    public function match(Request $request, string $id, string $related, string $decision): Response
    {
        return $this->run($request, DocumentAction::Review, function (ActorId $actor, TenantId $tenant) use ($request, $id, $related, $decision): Response {
            $doc   = $this->document($actor, $tenant, $id, DocumentAction::Review);
            $other = $this->document($actor, $tenant, $related, DocumentAction::View);
            if (!$this->matcher instanceof ThreeWayMatcher || !$this->matcher->enabled()) {
                throw new ExtractionNotFoundException();
            }
            $this->matcher->decide($tenant, $doc->id, self::ifMatch($request), $actor, $other->id, $decision === 'confirm' ? MatchDecision::Confirmed : MatchDecision::Rejected);

            return $this->json($this->presenter->matches($doc, $this->visibleMatches($doc, $actor, $tenant)), Response::HTTP_OK, $doc);
        });
    }

    /**
     * The proposals of a document whose other document the viewer may see.
     *
     * @return list<array{match: ThreeWayMatch, related: Extraction}>
     */
    private function visibleMatches(Extraction $doc, ActorId $actor, TenantId $tenant): array
    {
        $out = [];
        foreach ($this->matcher?->matchesFor($tenant, $doc) ?? [] as $entry) {
            if ($this->guard->may($actor, $tenant, DocumentAction::View, $entry['related'])) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * Approve or reject.
     */
    private function decide(Request $request, string $id, bool $approve): Response
    {
        return $this->run($request, DocumentAction::Approve, function (ActorId $actor, TenantId $tenant) use ($request, $id, $approve): Response {
            $doc     = $this->document($actor, $tenant, $id, DocumentAction::Approve);
            $version = self::ifMatch($request);
            $next    = $approve
                ? $this->review->approve($tenant, $doc->id, $version, $actor)
                : $this->review->reject($tenant, $doc->id, $version, $actor);

            return $this->json($this->detail($next, $actor, $tenant), Response::HTTP_OK, $next);
        });
    }

    /**
     * Link or unlink.
     */
    private function relink(Request $request, string $id, bool $link): Response
    {
        return $this->run($request, DocumentAction::Link, function (ActorId $actor, TenantId $tenant) use ($request, $id, $link): Response {
            $doc     = $this->document($actor, $tenant, $id, DocumentAction::Link);
            $version = self::ifMatch($request);
            $body    = self::body($request);
            try {
                $subject = new SubjectRef(self::member($body, 'type'), self::member($body, 'id'));
            } catch (InvalidArgumentException) {
                throw new InvalidReviewDataException(['subject']);
            }
            $next = $link
                ? $this->review->linkSubject($tenant, $doc->id, $version, $actor, $subject)
                : $this->review->unlinkSubject($tenant, $doc->id, $version, $actor, $subject);

            return $this->json($this->detail($next, $actor, $tenant), Response::HTTP_OK, $next);
        });
    }

    /**
     * The common path: the `Authorization` header, the guard, the rate limiter, then the action; every refusal
     * becomes a problem answer.
     *
     * @param callable(ActorId, TenantId): Response $then
     */
    private function run(Request $request, DocumentAction $action, callable $then): Response
    {
        try {
            $authorization = trim((string) $request->headers->get('Authorization', ''));
            if ($authorization === '' ? $this->options->requireAuthorizationHeader : !$this->options->allowsScheme($authorization)) {
                throw new ApiProblem(Response::HTTP_UNAUTHORIZED, ApiProblem::UNAUTHORIZED);
            }
            [$actor, $tenant] = $this->guard->enter($action);
            $this->limit($actor, $tenant);

            return $then($actor, $tenant);
        } catch (ApiProblem $e) {
            return $e->response();
        } catch (SecurityAccessDenied) {
            return (new ApiProblem(Response::HTTP_UNAUTHORIZED, ApiProblem::UNAUTHORIZED))->response();
        } catch (NotFoundHttpException|ExtractionNotFoundException) {
            return (new ApiProblem(Response::HTTP_NOT_FOUND, 'DOCX_002'))->response();
        } catch (ExportRefusedException $e) {
            return (new ApiProblem(Response::HTTP_NOT_FOUND, $e->errorCode()))->response();
        } catch (AccessDeniedHttpException|DomainAccessDenied) {
            return (new ApiProblem(Response::HTTP_FORBIDDEN, 'DOCX_008'))->response();
        } catch (StaleExtractionException $e) {
            return (new ApiProblem(Response::HTTP_CONFLICT, $e->errorCode()))->response();
        } catch (InvalidReviewDataException $e) {
            return (new ApiProblem(Response::HTTP_UNPROCESSABLE_ENTITY, $e->errorCode()))->response();
        } catch (IntakeRefusedException $e) {
            return (new ApiProblem(self::intakeStatus($e->reason), $e->errorCode(), $e->reason))->response();
        } catch (BadRequestException) {
            return (new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST))->response();
        } catch (ConcurrencyConflict $e) {
            $headers = $e->committed
                ? ['X-Conflict-Code' => 'CONFLICT_002']
                : ['Retry-After' => (string) ($e->retryAfterSeconds() ?? 1), 'X-Conflict-Code' => 'CONFLICT_001'];

            return (new ApiProblem(Response::HTTP_CONFLICT, $headers['X-Conflict-Code'], null, $headers))->response();
        }
    }

    /**
     * Consumes one token of the host rate limiter for the tenant and actor; a refusal is audited and answers 429.
     *
     * @throws ApiProblem
     */
    private function limit(ActorId $actor, TenantId $tenant): void
    {
        if (!$this->limiter instanceof RateLimiterFactoryInterface) {
            return;
        }
        // Hashed: actor ids may hold characters a cache key refuses (e-mail addresses).
        $limit = $this->limiter->create('document_extract_api.' . hash('sha256', $tenant->value . "\x1f" . $actor->value))->consume();
        if ($limit->isAccepted()) {
            return;
        }
        $this->audit->record(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED, $tenant, $actor, null, 'rate_limit');
        $wait = max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp());

        throw new ApiProblem(Response::HTTP_TOO_MANY_REQUESTS, ApiProblem::RATE_LIMITED, null, ['Retry-After' => (string) $wait]);
    }

    /**
     * The document of the tenant when the actor may do `$action` on it.
     */
    private function document(ActorId $actor, TenantId $tenant, string $id, DocumentAction $action): Extraction
    {
        $doc = $this->queries->get($tenant, DocumentId::isValid($id) ? new DocumentId($id) : throw new ExtractionNotFoundException());
        $this->guard->document($actor, $tenant, $action, $doc);

        return $doc;
    }

    /**
     * The status shape, with the earlier extraction of the same file and the split group (the first part's id) only
     * when the viewer may see that document (ZNT-I6).
     *
     * @return array<string, mixed>
     */
    private function detail(Extraction $doc, ActorId $actor, TenantId $tenant): array
    {
        $earlier = $doc->duplicateOf instanceof DocumentId ? $this->queries->find($tenant, $doc->duplicateOf) : null;
        if ($earlier instanceof Extraction && !$this->guard->may($actor, $tenant, DocumentAction::View, $earlier)) {
            $earlier = null;
        }
        $group = $doc->splitGroup;
        $first = $group instanceof DocumentId && $group->value !== $doc->id->value ? $this->queries->find($tenant, $group) : $doc;

        return $this->presenter->detail($doc, $actor, $earlier, $first instanceof Extraction && $this->guard->may($actor, $tenant, DocumentAction::View, $first));
    }

    /**
     * A JSON answer, with the ETag of `$doc`.
     *
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    private function json(array $data, int $status = Response::HTTP_OK, ?Extraction $doc = null, array $headers = []): JsonResponse
    {
        $response = new JsonResponse($data, $status, $headers + ($doc instanceof Extraction ? ['ETag' => self::etag($doc)] : []) + self::HEADERS);
        $response->setEncodingOptions(JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);

        return $response;
    }

    /**
     * The ETag of a version.
     */
    private static function etag(Extraction $doc): string
    {
        return '"v' . $doc->version . '"';
    }

    /**
     * The version named by `If-Match: "v<version>"`; missing or anything else ⇒ 428.
     *
     * @throws ApiProblem
     */
    private static function ifMatch(Request $request): int
    {
        $value = trim((string) $request->headers->get('If-Match', ''));
        if (preg_match('/\A"v([1-9][0-9]{0,8})"\z/D', $value, $m) !== 1) {
            throw new ApiProblem(Response::HTTP_PRECONDITION_REQUIRED, ApiProblem::PRECONDITION_REQUIRED);
        }

        return (int) $m[1];
    }

    /**
     * The JSON object of the body (`application/json` or `application/merge-patch+json`, at most
     * {@see self::MAX_JSON_BYTES}).
     *
     * @throws ApiProblem
     */
    private static function body(Request $request): stdClass
    {
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type', ''))[0]));
        if (!in_array($type, ['application/json', 'application/merge-patch+json'], true)) {
            throw new ApiProblem(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, ApiProblem::UNSUPPORTED_MEDIA_TYPE);
        }
        $content = $request->getContent();
        if (strlen($content) > self::MAX_JSON_BYTES) {
            throw new ApiProblem(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, ApiProblem::TOO_LARGE);
        }
        $body = json_decode($content, false, 32);
        if (!$body instanceof stdClass) {
            throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
        }

        return $body;
    }

    /**
     * A string member of an object.
     *
     * @throws ApiProblem
     */
    private static function member(mixed $object, string $name): string
    {
        $value = $object instanceof stdClass ? ($object->{$name} ?? null) : null;
        if (!is_string($value)) {
            throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
        }

        return $value;
    }

    /**
     * An optional non-negative integer member (null when absent).
     *
     * @throws ApiProblem
     */
    private static function position(mixed $object, string $name): ?int
    {
        $value = $object instanceof stdClass ? ($object->{$name} ?? null) : null;
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value < 0) {
            throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
        }

        return $value;
    }

    /**
     * The required `index` of a row operation.
     *
     * @throws ApiProblem
     */
    private static function index(mixed $object): int
    {
        return self::position($object, 'index') ?? throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
    }

    /**
     * The `values` of a row operation: row field => string (an integer is taken as its digits) or null.
     *
     * @throws ApiProblem|InvalidReviewDataException
     *
     * @return array<string, string|null>
     */
    private static function rowValues(mixed $object): array
    {
        $values = $object instanceof stdClass ? ($object->values ?? null) : null;
        if (!$values instanceof stdClass) {
            throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
        }
        $out = [];
        foreach (get_object_vars($values) as $field => $value) {
            $out[(string) $field] = self::value($value);
        }

        return $out;
    }

    /**
     * A field patch flattened to `path => value` (nested objects join their keys with dots; a JSON list, a boolean
     * or a fraction is refused: values are strings, integers or null).
     *
     * @throws ApiProblem|InvalidReviewDataException
     *
     * @return array<string, string|null>
     */
    private static function fieldPatch(mixed $patch): array
    {
        if (!$patch instanceof stdClass) {
            throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
        }
        $out = [];
        self::flatten($patch, '', 0, $out);
        if ($out === []) {
            throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
        }

        return $out;
    }

    /**
     * Walks a patch object.
     *
     * @param array<string, string|null> $out
     *
     * @throws InvalidReviewDataException
     */
    private static function flatten(stdClass $node, string $prefix, int $depth, array &$out): void
    {
        foreach (get_object_vars($node) as $key => $value) {
            $key = (string) $key;
            if ($depth >= self::MAX_DEPTH || count($out) >= self::MAX_PATHS || preg_match('/\A[a-z0-9_]{1,64}\z/D', $key) !== 1) {
                throw new InvalidReviewDataException();
            }
            $path = $prefix === '' ? $key : $prefix . '.' . $key;
            if ($value instanceof stdClass) {
                self::flatten($value, $path, $depth + 1, $out);
                continue;
            }
            $out[$path] = self::value($value);
        }
    }

    /**
     * A corrected value: a string, an integer (its digits) or null.
     *
     * @throws InvalidReviewDataException
     */
    private static function value(mixed $value): ?string
    {
        return match (true) {
            $value === null   => null,
            is_string($value) => $value,
            is_int($value)    => (string) $value,
            default           => throw new InvalidReviewDataException(),
        };
    }

    /**
     * The records of an upload: `subjects[]` as `type:id`.
     *
     * @throws IntakeRefusedException
     *
     * @return list<SubjectRef>
     */
    private function uploadSubjects(Request $request): array
    {
        $raw = $request->request->all('subjects');
        if (count($raw) > $this->settings->maxSubjects || !array_is_list($raw)) {
            throw new IntakeRefusedException(IntakeRefusedException::SUBJECT);
        }
        $out = [];
        foreach ($raw as $value) {
            $parts = is_string($value) ? explode(':', $value, 2) : [];
            try {
                $out[] = count($parts) === 2 ? new SubjectRef($parts[0], $parts[1]) : throw new InvalidArgumentException('No separator.');
            } catch (InvalidArgumentException) {
                throw new IntakeRefusedException(IntakeRefusedException::SUBJECT);
            }
        }

        return $out;
    }

    /**
     * An optional query parameter: null when absent or empty; a non-string value is refused.
     *
     * @throws ApiProblem
     */
    private static function optionalQuery(Request $request, string $name): ?string
    {
        if (!$request->query->has($name)) {
            return null;
        }
        $value = $request->query->all()[$name];
        if (!is_string($value)) {
            throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
        }

        return $value === '' ? null : $value;
    }

    /**
     * The statuses of `?status=` (comma separated).
     *
     * @throws ApiProblem
     *
     * @return list<ExtractionStatus>
     */
    private static function statuses(?string $value): array
    {
        if ($value === null) {
            return [];
        }
        $out = [];
        foreach (explode(',', $value) as $name) {
            $out[] = ExtractionStatus::tryFrom($name) ?? throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
        }

        return $out;
    }

    /**
     * A date filter: `YYYY-MM-DD` (the start of the day for `from`, its end for `to`, UTC) or an RFC 3339 time.
     *
     * @throws ApiProblem
     */
    private static function date(Request $request, string $name, bool $endOfDay): ?DateTimeImmutable
    {
        $value = self::optionalQuery($request, $name);
        if ($value === null) {
            return null;
        }
        $utc = new DateTimeZone('UTC');
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value . ($endOfDay ? ' 23:59:59' : ' 00:00:00'), $utc);
            if ($date !== false && $date->format('Y-m-d') === $value) {
                return $date;
            }
        } elseif (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})\z/D', $value) === 1) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
            if ($date !== false && $date->format('Y-m-d\TH:i:s') === substr($value, 0, 19)) {
                // `@<timestamp>` is UTC.
                return new DateTimeImmutable('@' . $date->getTimestamp());
            }
        }

        throw new ApiProblem(Response::HTTP_BAD_REQUEST, ApiProblem::INVALID_REQUEST);
    }

    /**
     * Whether the client prefers CSV over JSON.
     */
    private static function wantsCsv(Request $request): bool
    {
        foreach ($request->getAcceptableContentTypes() as $type) {
            if ($type === 'text/csv') {
                return true;
            }
            if ($type === 'application/json' || str_contains($type, '*')) {
                return false;
            }
        }

        return false;
    }

    /**
     * The status of an intake refusal: 413 for the size, 415 for the media type, 409 for a reused idempotency key,
     * 422 otherwise.
     */
    private static function intakeStatus(string $reason): int
    {
        return match ($reason) {
            IntakeRefusedException::SIZE => Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
            IntakeRefusedException::TYPE,
            IntakeRefusedException::CONVERTER            => Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
            IntakeRefusedException::IDEMPOTENCY_CONFLICT => Response::HTTP_CONFLICT,
            default                                      => Response::HTTP_UNPROCESSABLE_ENTITY,
        };
    }
}
