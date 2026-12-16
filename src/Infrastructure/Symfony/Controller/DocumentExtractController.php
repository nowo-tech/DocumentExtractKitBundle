<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Application\ExportService;
use Nowo\DocumentExtractKitBundle\Application\ExtractionQueries;
use Nowo\DocumentExtractKitBundle\Application\IntakeRequest;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Application\ReviewService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Exception\DocumentExtractKitException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExportRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\InvalidReviewDataException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\StaleExtractionException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Severity;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\DecisionType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\FormProfile;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\ReviewType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\UploadType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing\DocumentExtractRouteLoader;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DocumentExtractGuard;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\UiKitBundle\View\Action;
use Nowo\UiKitBundle\View\Column;
use Nowo\UiKitBundle\View\Crumb;
use Nowo\UiKitBundle\View\DetailItem;
use Nowo\UiKitBundle\View\DetailSection;
use Nowo\UiKitBundle\View\EmptyState;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\Label;
use Nowo\UiKitBundle\View\ListPage;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UiKitBundle\View\ShowPage;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function array_key_exists;
use function array_map;
use function ceil;
use function fclose;
use function fopen;
use function in_array;
use function is_array;
use function is_numeric;
use function is_scalar;
use function is_string;
use function number_format;
use function str_replace;
use function str_starts_with;
use function trim;

/**
 * The review pages (REQ-UI-002 / REQ-UI-003): the list of extractions (filter by status), the upload form, the
 * review page (source preview beside the extracted fields, issues, field confidence, corrections, approve / reject)
 * and the exports of approved data.
 *
 * Every action starts with {@see DocumentExtractGuard}: no user ⇒ the firewall's entry point; no tenant or a foreign
 * id ⇒ 404; no permission ⇒ 403. Every POST is a FormKit form with the `nowo_document_extract_kit` CSRF token. A
 * review names the version the reviewer saw: a newer version answers 409 with code `DOCX_003` (reload, no
 * `X-Conflict-Code`); a lasting database lock conflict answers 409 `CONFLICT_001` + `Retry-After` (nothing committed)
 * or `CONFLICT_002` (part committed, no `Retry-After`). Messages are static and translated, never a document value.
 * The source preview is served with a restrictive CSP (sandboxed for images), `nosniff` and `no-store`. Stateless.
 */
final readonly class DocumentExtractController
{
    /** Media types previewed inline; anything else is a download. */
    public const INLINE = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];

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
        private Environment $twig,
        private FormFactoryInterface $forms,
        private UrlGeneratorInterface $urls,
        private UiOptions $options,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * `GET <prefix>`: the extractions of the tenant, newest first, filtered by `?status=`.
     */
    public function index(Request $request): Response
    {
        return $this->handle($request, function () use ($request): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::View);
            $status   = ExtractionStatus::tryFrom((string) $request->query->get('status', ''));
            $page     = \max(1, $request->query->getInt('page', 1));
            $subject  = $this->subjectFromQuery($request);
            [$items, $total] = $this->queries->page($tenant, $status === null ? [] : [$status], null, $subject, $page, $this->options->perPage);

            $rows = array_map(fn (Extraction $e): array => [
                'href'       => $this->url('show', ['id' => $e->id->value]),
                'created'    => $e->createdAt->format('Y-m-d H:i'),
                'type'       => $this->trans('document_extract.type.' . $e->documentType),
                'status'     => $e->status->value,
                'status_label' => $this->trans('document_extract.status.' . $e->status->value),
                'tone'       => self::tone($e->status),
                'confidence' => $e->confidence === null ? '—' : number_format($e->confidence * 100, 0) . ' %',
                'issues'     => $e->errorCount(),
                'engine'     => $e->engine ?? '—',
            ], $items);
            $actions = [];
            if ($this->guard->may($actor, $tenant, DocumentAction::Upload)) {
                $actions[] = new Action('create', $this->label('document_extract.ui.upload.title'), $this->url('upload', [], $subject === null ? [] : ['subject_type' => $subject->type, 'subject_id' => $subject->id]), attributes: ['data-testid' => 'document-extract-upload-open']);
            }
            if ($this->guard->may($actor, $tenant, DocumentAction::Export)) {
                foreach ($this->queries->typeNames() as $type) {
                    $actions[] = new Action('download', $this->label('document_extract.ui.export.json', ['%type%' => $this->trans('document_extract.type.' . $type)]), $this->url('export', ['type' => $type, 'format' => 'json']), attributes: ['data-testid' => 'document-extract-export-' . $type]);
                }
            }
            $listPage = new ListPage(
                $this->header('document_extract.ui.index.title', 'document_extract.ui.index.intro', $actions, [new Crumb($this->label('document_extract.ui.index.title'))]),
                [
                    new Column('created', $this->label('document_extract.ui.index.created')),
                    new Column('type', $this->label('document_extract.ui.index.type')),
                    new Column('status', $this->label('document_extract.ui.index.status')),
                    new Column('confidence', $this->label('document_extract.ui.index.confidence'), align: 'end'),
                    new Column('issues', $this->label('document_extract.ui.index.issues'), align: 'end'),
                    new Column('engine', $this->label('document_extract.ui.index.engine')),
                ],
                $rows,
                empty: new EmptyState($this->label('document_extract.ui.index.empty_title'), $this->label('document_extract.ui.index.empty')),
                caption: $this->label('document_extract.ui.index.caption'),
                bundle: FormProfile::DOMAIN,
                layout: $this->options->layout,
                attributes: ['data-testid' => 'document-extract-index'],
            );

            return $this->render('@NowoDocumentExtractKitBundle/index.html.twig', [
                'page'     => $listPage,
                'statuses' => array_map(fn (ExtractionStatus $s): array => ['value' => $s->value, 'label' => $this->trans('document_extract.status.' . $s->value), 'href' => $this->url('index', [], ['status' => $s->value]), 'current' => $s === $status], ExtractionStatus::cases()),
                'all_href' => $this->url('index'),
                'prev_href' => $page > 1 ? $this->url('index', [], ['page' => $page - 1] + ($status === null ? [] : ['status' => $status->value])) : null,
                'next_href' => $page < (int) ceil($total / $this->options->perPage) ? $this->url('index', [], ['page' => $page + 1] + ($status === null ? [] : ['status' => $status->value])) : null,
            ]);
        });
    }

    /**
     * `GET|POST <prefix>/upload`: upload a document (`?subject_type=&subject_id=` attach it to a host record).
     */
    public function upload(Request $request): Response
    {
        return $this->handle($request, function () use ($request): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Upload);
            $subject = $this->subjectFromQuery($request);
            $form    = $this->forms->create(UploadType::class, ['subject_type' => $subject?->type, 'subject_id' => $subject?->id], ['document_types' => $this->queries->typeNames(), 'max_bytes' => $this->settings->maxBytes()]);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                /** @var array<string, mixed> $data */
                $data = $form->getData();
                $file = $data['file'] ?? null;
                try {
                    $posted = SubjectRef::fromNullable(self::nullableString($data['subject_type'] ?? null), self::nullableString($data['subject_id'] ?? null));
                } catch (InvalidArgumentException) {
                    $posted = null;
                    $form->addError(new FormError($this->trans('document_extract.error.subject')));
                }
                if ($form->getErrors()->count() === 0 && $file instanceof UploadedFile) {
                    try {
                        $extraction = $this->intake->intake(new IntakeRequest($tenant, $actor, (string) $data['document_type'], $file->getPathname(), $posted));

                        return new Response('', Response::HTTP_SEE_OTHER, ['Location' => $this->url('show', ['id' => $extraction->id->value])]);
                    } catch (IntakeRefusedException $e) {
                        $form->addError(new FormError($this->trans($e->messageKey())));
                    }
                }
            }
            $page = new FormPage(
                $this->header('document_extract.ui.upload.title', 'document_extract.ui.upload.intro', [], [new Crumb($this->label('document_extract.ui.index.title'), $this->url('index')), new Crumb($this->label('document_extract.ui.upload.title'))]),
                $form->createView(),
                $this->label('document_extract.ui.upload.submit'),
                $this->url('index'),
                bundle: FormProfile::DOMAIN,
                layout: $this->options->layout,
                attributes: ['data-testid' => 'document-extract-upload'],
            );

            return $this->render('@NowoDocumentExtractKitBundle/upload.html.twig', ['page' => $page], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
        });
    }

    /**
     * `GET <prefix>/{id}`: the review page.
     */
    public function show(Request $request, string $id): Response
    {
        return $this->handle($request, function () use ($id): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::View);
            $extraction = $this->queries->get($tenant, self::id($id));

            return $this->showPage($extraction, $actor, $tenant);
        });
    }

    /**
     * `GET <prefix>/{id}/source`: the source file (inline preview for PDF and images, else a download).
     */
    public function source(Request $request, string $id): Response
    {
        return $this->handle($request, function () use ($id): Response {
            [, $tenant] = $this->guard->enter(DocumentAction::View);
            $extraction = $this->queries->get($tenant, self::id($id));
            $bytes      = $this->queries->source($extraction);
            $inline     = in_array($extraction->source->mediaType, self::INLINE, true);

            return new Response($bytes, Response::HTTP_OK, [
                'Content-Type'            => $inline ? $extraction->source->mediaType : 'application/octet-stream',
                'Content-Disposition'     => ($inline ? 'inline' : 'attachment') . '; filename="document-' . $extraction->id->value . '"',
                // Browsers do not render a PDF in a sandboxed context; images are sandboxed.
                'Content-Security-Policy' => $extraction->source->mediaType === 'application/pdf' ? "default-src 'none'; object-src 'self'; frame-ancestors 'self'" : "sandbox; default-src 'none'; img-src 'self'; frame-ancestors 'self'",
                'X-Content-Type-Options'  => 'nosniff',
                'Cache-Control'           => 'no-store, private',
                'Referrer-Policy'         => 'no-referrer',
            ]);
        });
    }

    /**
     * `POST <prefix>/{id}/correct`: save corrections.
     */
    public function correct(Request $request, string $id): Response
    {
        return $this->handle($request, function () use ($request, $id): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Review);
            $extraction = $this->queries->get($tenant, self::id($id));
            $fields     = $this->scalarFields($extraction);
            $form       = $this->forms->create(ReviewType::class, null, ['fields' => $fields, 'document_type' => $extraction->documentType]);
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                return $this->showPage($extraction, $actor, $tenant, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            /** @var array<string, mixed> $data */
            $data    = $form->getData();
            $values  = $this->values($extraction);
            $changes = [];
            foreach ($fields as $path) {
                $submitted = self::nullableString($data[ReviewType::fieldName($path)] ?? null);
                if ($submitted !== ($values[$path] ?? null)) {
                    $changes[$path] = $submitted;
                }
            }
            if ($changes !== []) {
                try {
                    $this->review->correct($tenant, $extraction->id, self::version($data), $actor, $changes);
                } catch (InvalidReviewDataException $e) {
                    $form->addError(new FormError($this->trans($e->messageKey())));

                    return $this->showPage($extraction, $actor, $tenant, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            return new Response('', Response::HTTP_SEE_OTHER, ['Location' => $this->url('show', ['id' => $extraction->id->value])]);
        });
    }

    /**
     * `POST <prefix>/{id}/approve`.
     */
    public function approve(Request $request, string $id): Response
    {
        return $this->decide($request, $id, true);
    }

    /**
     * `POST <prefix>/{id}/reject`.
     */
    public function reject(Request $request, string $id): Response
    {
        return $this->decide($request, $id, false);
    }

    /**
     * `GET <prefix>/export/{type}.{format}?table=`: approved extractions of a type.
     */
    public function export(Request $request, string $type, string $format): Response
    {
        return $this->handle($request, function () use ($request, $type, $format): Response {
            [, $tenant] = $this->guard->enter(DocumentAction::Export);
            $table     = (string) $request->query->get('table', 'header');
            $formatter = $this->exports->formatter($format);
            $subject   = $this->subjectFromQuery($request);
            if ($this->queries->type($type) === null || !array_key_exists($table, $this->queries->type($type)?->csvTables() ?? [])) {
                throw new ExportRefusedException();
            }
            $exports = $this->exports;

            return new StreamedResponse(static function () use ($exports, $tenant, $type, $format, $table, $subject): void {
                $out = fopen('php://output', 'wb');
                if ($out !== false) {
                    $exports->export($tenant, $type, $format, $out, $table, $subject);
                    fclose($out);
                }
            }, Response::HTTP_OK, [
                'Content-Type'           => $formatter->mediaType(),
                'Content-Disposition'    => 'attachment; filename="' . $this->exports->fileName($type, $format, $table) . '"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control'          => 'no-store, private',
            ]);
        });
    }

    /**
     * Approve or reject.
     */
    private function decide(Request $request, string $id, bool $approve): Response
    {
        return $this->handle($request, function () use ($request, $id, $approve): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Review);
            $extraction = $this->queries->get($tenant, self::id($id));
            $form       = $this->forms->createNamed('document_extract_decision', DecisionType::class);
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                return $this->showPage($extraction, $actor, $tenant, null, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            /** @var array<string, mixed> $data */
            $data    = $form->getData();
            $version = self::version($data);
            $approve
                ? $this->review->approve($tenant, $extraction->id, $version, $actor)
                : $this->review->reject($tenant, $extraction->id, $version, $actor);

            return new Response('', Response::HTTP_SEE_OTHER, ['Location' => $this->url('show', ['id' => $extraction->id->value])]);
        });
    }

    /**
     * The review page of an extraction.
     *
     * @param FormInterface<mixed>|null $reviewForm a submitted form with errors, or null for a fresh one
     */
    private function showPage(Extraction $extraction, ActorId $actor, TenantId $tenant, ?FormInterface $reviewForm = null, int $status = Response::HTTP_OK): Response
    {
        $canReview = $extraction->status->isReviewable() && $this->guard->may($actor, $tenant, DocumentAction::Review);
        $values    = $this->values($extraction);
        $items     = [
            new DetailItem($this->label('document_extract.ui.show.status'), $this->trans('document_extract.status.' . $extraction->status->value), badge: self::tone($extraction->status)),
            new DetailItem($this->label('document_extract.ui.show.type'), $this->trans('document_extract.type.' . $extraction->documentType)),
            new DetailItem($this->label('document_extract.ui.show.engine'), $extraction->engine === null ? '—' : $extraction->engine . ($extraction->model === null ? '' : ' (' . $extraction->model . ')')),
            new DetailItem($this->label('document_extract.ui.show.confidence'), $extraction->confidence === null ? '—' : number_format($extraction->confidence * 100, 0) . ' %'),
            new DetailItem($this->label('document_extract.ui.show.uploaded'), $extraction->createdAt->format('Y-m-d H:i')),
        ];
        if ($extraction->subject !== null) {
            $items[] = new DetailItem($this->label('document_extract.ui.show.subject'), $extraction->subject->type . ' #' . $extraction->subject->id);
        }
        foreach ($extraction->partyMatches as $role => $match) {
            $items[] = new DetailItem($this->label('document_extract.ui.show.matched', ['%role%' => $this->trans('document_extract.role.' . $role)]), $match->label . ' (' . number_format($match->confidence * 100, 0) . ' %)', attributes: ['data-testid' => 'document-extract-match-' . $role]);
        }
        if ($extraction->failure !== null) {
            $items[] = new DetailItem($this->label('document_extract.ui.show.failure'), $this->trans('document_extract.failure.' . $extraction->failure));
        }

        $review = null;
        $decisions = [];
        if ($canReview) {
            $fields = $this->scalarFields($extraction);
            if ($reviewForm === null) {
                $initial = ['version' => (string) $extraction->version];
                foreach ($fields as $path) {
                    $initial[ReviewType::fieldName($path)] = $values[$path] ?? null;
                }
                $reviewForm = $this->forms->create(ReviewType::class, $initial, ['fields' => $fields, 'document_type' => $extraction->documentType, 'action' => $this->url('correct', ['id' => $extraction->id->value])]);
            }
            $review = $reviewForm->createView();
            foreach (['approve', 'reject'] as $decision) {
                $decisions[$decision] = $this->forms->createNamed('document_extract_decision', DecisionType::class, ['version' => (string) $extraction->version], ['action' => $this->url($decision, ['id' => $extraction->id->value])])->createView();
            }
        }

        $rows = [];
        foreach ($values as $path => $value) {
            $rows[] = ['path' => $path, 'label' => $this->trans('document_extract.field.' . $extraction->documentType . '.' . self::generic($path)), 'value' => $value, 'confidence' => $extraction->fieldConfidence[$path] ?? null];
        }
        $page = new ShowPage(
            $this->header(
                $this->label('document_extract.ui.show.title', ['%type%' => $this->trans('document_extract.type.' . $extraction->documentType)]),
                null,
                [new Action('prev', $this->label('document_extract.ui.show.back'), $this->url('index'))],
                [new Crumb($this->label('document_extract.ui.index.title'), $this->url('index')), new Crumb($this->label('document_extract.ui.show.crumb'))],
            ),
            [new DetailSection($this->label('document_extract.ui.show.summary'), $items, 'document-extract-summary')],
            bundle: FormProfile::DOMAIN,
            layout: $this->options->layout,
            attributes: ['data-testid' => 'document-extract-show', 'data-status' => $extraction->status->value, 'data-version' => (string) $extraction->version],
        );

        return $this->render('@NowoDocumentExtractKitBundle/show.html.twig', [
            'page'        => $page,
            'extraction'  => $extraction,
            'issues'      => array_map(fn ($issue): array => ['code' => $issue->code, 'field' => $issue->field, 'error' => $issue->severity === Severity::Error, 'message' => $this->trans('document_extract.issue.' . $issue->code)], $extraction->issues),
            'fields'      => $rows,
            'preview'     => $extraction->isSourcePurged() ? null : $this->url('source', ['id' => $extraction->id->value]),
            'preview_kind' => str_starts_with($extraction->source->mediaType, 'image/') ? 'image' : ($extraction->source->mediaType === 'application/pdf' ? 'pdf' : 'download'),
            'review_form' => $review,
            'decisions'   => $decisions,
        ], $status);
    }

    /**
     * Runs a page, mapping the bundle's errors to responses.
     *
     * @param callable(): Response $page
     */
    private function handle(Request $request, callable $page): Response
    {
        try {
            return $page();
        } catch (ExtractionNotFoundException|ExportRefusedException $e) {
            throw new NotFoundHttpException('Not found.', $e);
        } catch (StaleExtractionException $e) {
            return $this->message('document_extract.ui.message.stale', $e, Response::HTTP_CONFLICT);
        } catch (ConcurrencyConflict $e) {
            $headers = $e->committed
                ? ['X-Conflict-Code' => 'CONFLICT_002']
                : ['Retry-After' => (string) ($e->retryAfterSeconds() ?? 1), 'X-Conflict-Code' => 'CONFLICT_001'];

            return $this->message($e->committed ? 'document_extract.ui.message.partial' : 'document_extract.ui.message.conflict', null, Response::HTTP_CONFLICT, $headers, $headers['X-Conflict-Code']);
        }
    }

    /**
     * A message page.
     *
     * @param array<string, string> $headers
     */
    private function message(string $key, ?DocumentExtractKitException $e, int $status, array $headers = [], ?string $code = null): Response
    {
        $items = [new DetailItem($this->label('document_extract.ui.message.what'), $this->trans($key))];
        if ($e !== null) {
            $items[] = new DetailItem($this->label('document_extract.ui.message.code'), $e->errorCode());
        }

        return $this->render('@NowoDocumentExtractKitBundle/message.html.twig', [
            'page' => new ShowPage(
                $this->header('document_extract.ui.message.title', null, [new Action('prev', $this->label('document_extract.ui.message.back'), $this->url('index'))], []),
                [new DetailSection(null, $items, 'document-extract-message')],
                bundle: FormProfile::DOMAIN,
                layout: $this->options->layout,
                attributes: ['data-testid' => 'document-extract-message', 'data-code' => $code ?? $e?->errorCode() ?? ''],
            ),
        ], $status, $headers);
    }

    /**
     * Editable scalar paths of the header (lines and movements are reviewed in the table, corrected through the API
     * of the review service).
     *
     * @return list<string>
     */
    private function scalarFields(Extraction $extraction): array
    {
        $type = $this->queries->type($extraction->documentType);
        $out  = [];
        foreach ($type?->editableFields() ?? [] as $path) {
            if (!\str_contains($path, '*')) {
                $out[] = $path;
            }
        }

        return $out;
    }

    /**
     * Scalar leaves of the payload by dotted path, as strings.
     *
     * @return array<string, string|null>
     */
    private function values(Extraction $extraction): array
    {
        $out  = [];
        $walk = static function (array $data, string $prefix) use (&$walk, &$out): void {
            foreach ($data as $key => $value) {
                $path = $prefix . $key;
                if (is_array($value)) {
                    $walk($value, $path . '.');
                } else {
                    $out[$path] = $value === null || !is_scalar($value) ? null : (string) $value;
                }
            }
        };
        $walk($extraction->payload, '');

        return $out;
    }

    /**
     * `lines.3.amount` → `lines.*.amount` (translation keys).
     */
    private static function generic(string $path): string
    {
        return (string) \preg_replace('/\.\d+\./', '.*.', $path);
    }

    /**
     * The id of a route attribute (the route already checks the pattern).
     */
    private static function id(string $id): DocumentId
    {
        return DocumentId::isValid($id) ? new DocumentId($id) : throw new ExtractionNotFoundException();
    }

    /**
     * The version a form carried.
     *
     * @param array<string, mixed> $data
     */
    private static function version(array $data): int
    {
        $version = $data['version'] ?? null;

        return is_numeric($version) ? (int) $version : 0;
    }

    /**
     * A trimmed string, or null when empty.
     */
    private static function nullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * The subject of `?subject_type=&subject_id=`, or null (also when malformed).
     */
    private function subjectFromQuery(Request $request): ?SubjectRef
    {
        try {
            return SubjectRef::fromNullable(self::nullableString($request->query->get('subject_type')), self::nullableString($request->query->get('subject_id')));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Badge tone of a status.
     */
    private static function tone(ExtractionStatus $status): string
    {
        return match ($status) {
            ExtractionStatus::Approved      => 'success',
            ExtractionStatus::Rejected, ExtractionStatus::Failed => 'danger',
            ExtractionStatus::PendingReview => 'warning',
            default                         => 'info',
        };
    }

    /**
     * Renders with `no-store`.
     *
     * @param array<string, mixed> $context
     * @param array<string, string> $headers
     */
    private function render(string $template, array $context, int $status = Response::HTTP_OK, array $headers = []): Response
    {
        return new Response($this->twig->render($template, $context), $status, $headers + ['Cache-Control' => 'no-store, private']);
    }

    /**
     * A page header.
     *
     * @param list<Action> $actions
     * @param list<Crumb> $crumbs
     */
    private function header(Label|string $title, ?string $intro, array $actions, array $crumbs): PageHeader
    {
        return new PageHeader(is_string($title) ? $this->label($title) : $title, $intro === null ? null : $this->label($intro), $actions, $this->options->breadcrumbs ? $crumbs : []);
    }

    /**
     * A URL of a page.
     *
     * @param array<string, string> $params
     * @param array<string, string|int> $query
     */
    private function url(string $page, array $params = [], array $query = []): string
    {
        return $this->urls->generate(DocumentExtractRouteLoader::PREFIX . $page, $params + $query);
    }

    /**
     * A label of the bundle's domain.
     *
     * @param array<string, string> $params
     */
    private function label(string $key, array $params = []): Label
    {
        return new Label($key, FormProfile::DOMAIN, $params);
    }

    /**
     * A translated text of the bundle's domain.
     *
     * @param array<string, string> $params
     */
    private function trans(string $key, array $params = []): string
    {
        return $this->translator?->trans($key, $params, FormProfile::DOMAIN) ?? str_replace(\array_keys($params), $params, $key);
    }
}
