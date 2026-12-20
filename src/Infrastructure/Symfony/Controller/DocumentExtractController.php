<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller;

use DateTimeImmutable;
use InvalidArgumentException;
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
use Nowo\DocumentExtractKitBundle\Domain\Model\MatchDecision;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Severity;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\DecisionType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\FormProfile;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\ReviewType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\RowType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Form\UploadType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing\DocumentExtractRouteLoader;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DocumentExtractGuard;
use Nowo\TransactionContract\ConcurrencyConflict;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Nowo\UiKitBundle\Twig\ThemeExtension;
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
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function ceil;
use function count;
use function fclose;
use function fopen;
use function fpassthru;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_numeric;
use function is_scalar;
use function is_string;
use function max;
use function min;
use function number_format;
use function preg_match;
use function preg_quote;
use function str_replace;
use function str_starts_with;
use function trim;

/**
 * The review pages (REQ-UI-002 / REQ-UI-003): the list of extractions (filter by status), the upload form, the
 * review page (source preview beside the extracted fields, issues, field confidence, suggested host records,
 * corrections, approve / reject, links to host records) and the exports of approved data.
 *
 * Every action starts with {@see DocumentExtractGuard}: no user ⇒ the firewall's entry point; no tenant or a foreign
 * id ⇒ 404; no permission ⇒ 403; then the access checker is asked about the document itself (a document the actor
 * may not view ⇒ 404), and every exported row is filtered the same way. Host records are labelled at view time by
 * the host (hidden when the viewer may not see them). Every POST is a FormKit form with the `nowo_document_extract_kit` CSRF token. A
 * review names the version the reviewer saw: a newer version answers 409 with code `DOCX_003` (reload, no
 * `X-Conflict-Code`); a lasting database lock conflict answers 409 `CONFLICT_001` + `Retry-After` (nothing committed)
 * or `CONFLICT_002` (part committed, no `Retry-After`). Messages are static and translated, never a document value.
 * The source preview is served with a restrictive CSP (sandboxed for images), `nosniff` and `no-store`. Stateless.
 */
final readonly class DocumentExtractController
{
    /** Id of the deferred upload dialog of the list page. */
    public const UPLOAD_DIALOG = 'document-extract-upload-dialog';

    /** Id of the deferred row dialog of the review page (add, edit and remove a line, tax or movement). */
    public const ROW_DIALOG = 'document-extract-row-dialog';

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
        private SubjectAccessInterface $subjectAccess,
        private Auditor $audit,
        private RemoteDialogResponder $dialog,
        private ?TranslatorInterface $translator = null,
        private ClockInterface $clock = new NativeClock(),
        private ?ThreeWayMatcher $matcher = null,
    ) {
    }

    /**
     * `GET <prefix>`: the extractions of the tenant, newest first, filtered by `?status=`.
     */
    public function index(Request $request): Response
    {
        return $this->handle(function () use ($request): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::View);
            $status           = ExtractionStatus::tryFrom((string) $request->query->get('status', ''));
            $page             = max(1, $request->query->getInt('page', 1));
            $subject          = $this->subjectFromQuery($request);
            [$items, $total]  = $this->queries->page($tenant, $status === null ? [] : [$status], null, $subject, $page, $this->options->perPage);
            $items            = array_values(array_filter($items, fn (Extraction $e): bool => $this->guard->may($actor, $tenant, DocumentAction::View, $e)));

            $rows = array_map(fn (Extraction $e): array => [
                'href'         => $this->url('show', ['id' => $e->id->value]),
                'created'      => $e->createdAt->format('Y-m-d H:i'),
                'type'         => $this->trans('document_extract.type.' . $e->documentType),
                'status'       => $e->status->value,
                'status_label' => $this->trans('document_extract.status.' . $e->status->value),
                'tone'         => self::tone($e->status),
                'confidence'   => $e->confidence === null ? '—' : number_format($e->confidence * 100, 0) . ' %',
                'issues'       => $e->errorCount(),
                'engine'       => $e->engine ?? '—',
            ], $items);
            $actions   = [];
            $uploadUrl = null;
            if ($this->guard->may($actor, $tenant, DocumentAction::Upload)) {
                $uploadUrl = $this->url('upload', [], $subject instanceof SubjectRef ? ['subject_type' => $subject->type, 'subject_id' => $subject->id] : []);
                // REQ-UI-001 modals rule 8: a plain link (no-JS path and deep link) that opens the upload form in the deferred modal.
                $actions[] = new Action('create', $this->label('document_extract.ui.upload.title'), $uploadUrl, attributes: ['data-testid' => 'document-extract-upload-open'] + ThemeExtension::remoteFormOpener(self::UPLOAD_DIALOG, $this->trans('document_extract.ui.upload.title'), false, $uploadUrl));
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
                'page'          => $listPage,
                'upload_dialog' => $uploadUrl === null ? null : self::UPLOAD_DIALOG,
                'statuses'      => array_map(fn (ExtractionStatus $s): array => ['value' => $s->value, 'label' => $this->trans('document_extract.status.' . $s->value), 'href' => $this->url('index', [], ['status' => $s->value]), 'current' => $s === $status], ExtractionStatus::cases()),
                'all_href'      => $this->url('index'),
                'prev_href'     => $page > 1 ? $this->url('index', [], ['page' => $page - 1] + ($status === null ? [] : ['status' => $status->value])) : null,
                'next_href'     => $page < (int) ceil($total / $this->options->perPage) ? $this->url('index', [], ['page' => $page + 1] + ($status === null ? [] : ['status' => $status->value])) : null,
            ]);
        });
    }

    /**
     * `GET|POST <prefix>/upload`: upload a document (`?subject_type=&subject_id=` attach it to a host record).
     */
    public function upload(Request $request): Response
    {
        return $this->handle(function () use ($request): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Upload);
            $subject          = $this->subjectFromQuery($request);
            $form             = $this->forms->create(UploadType::class, ['subject_type' => $subject?->type, 'subject_id' => $subject?->id, 'idempotency_key' => bin2hex(random_bytes(16))], ['document_types' => $this->queries->typeNames(), 'max_bytes' => $this->settings->maxBytes($tenant)]);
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
                        $extraction = $this->intake->intake(new IntakeRequest($tenant, $actor, self::scalar($data['document_type'] ?? null), $file->getPathname(), $posted instanceof SubjectRef ? [$posted] : [], self::nullableString($data['idempotency_key'] ?? null)));

                        // 303 for the full page, 204 + X-Nowo-Redirect inside the dialog (to the review page).
                        return $this->dialog->redirect($this->url('show', ['id' => $extraction->id->value]), request: $request);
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

            // One URL, two modes: the dialog request gets the form fragment, anything else the full page; both vary on the header.
            $template = $this->dialog->template('@NowoDocumentExtractKitBundle/upload.html.twig', '@NowoDocumentExtractKitBundle/_upload_fragment.html.twig', $request);

            return $this->dialog->fragment($this->render($template, ['page' => $page], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        });
    }

    /**
     * `GET <prefix>/{id}`: the review page.
     */
    public function show(Request $request, string $id): Response
    {
        return $this->handle(function () use ($request, $id): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::View);
            $extraction       = $this->queries->get($tenant, self::id($id));
            $this->guard->document($actor, $tenant, DocumentAction::View, $extraction);

            return $this->showPage($extraction, $actor, $tenant, request: $request);
        });
    }

    /**
     * `GET <prefix>/{id}/source`: the source file (inline preview for PDF and images, else a download).
     */
    public function source(Request $request, string $id): Response
    {
        return $this->handle(function () use ($id): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::View);
            $extraction       = $this->queries->get($tenant, self::id($id));
            $this->guard->document($actor, $tenant, DocumentAction::View, $extraction);
            $stream = $this->queries->source($extraction);
            $inline = in_array($extraction->source->mediaType, self::INLINE, true);
            $this->audit->record(AuditEntry::SOURCE_VIEW, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, $extraction->id, null, ['inline' => $inline]);

            return new StreamedResponse(static function () use ($stream): void {
                fpassthru($stream);
                fclose($stream);
            }, Response::HTTP_OK, [
                'Content-Type'        => $inline ? $extraction->source->mediaType : 'application/octet-stream',
                'Content-Length'      => (string) $extraction->source->size,
                'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="document-' . $extraction->id->value . '"',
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
        return $this->handle(function () use ($request, $id): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Review);
            $extraction       = $this->queries->get($tenant, self::id($id));
            $this->guard->document($actor, $tenant, DocumentAction::Review, $extraction);
            $fields = $this->scalarFields($extraction);
            $form   = $this->forms->create(ReviewType::class, null, ['fields' => $fields, 'document_type' => $extraction->documentType]);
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
     * `GET|POST <prefix>/{id}/rows/{collection}/add`: add a row to a list (a full page, or the fragment of the row dialog).
     */
    public function addRow(Request $request, string $id, string $collection): Response
    {
        return $this->row($request, $id, $collection, null, false);
    }

    /**
     * `GET|POST <prefix>/{id}/rows/{collection}/{index}/edit`: change (and move) a row (page or dialog fragment).
     */
    public function editRow(Request $request, string $id, string $collection, string $index): Response
    {
        return $this->row($request, $id, $collection, $index, false);
    }

    /**
     * `GET|POST <prefix>/{id}/rows/{collection}/{index}/remove`: confirm and remove a row (page or dialog fragment).
     */
    public function removeRow(Request $request, string $id, string $collection, string $index): Response
    {
        return $this->row($request, $id, $collection, $index, true);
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
     * `POST <prefix>/{id}/reopen`: reopen an automatic approval within its window (Q-DX2-8); access `approve`.
     */
    public function reopen(Request $request, string $id): Response
    {
        return $this->handle(function () use ($request, $id): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Approve);
            $extraction       = $this->queries->get($tenant, self::id($id));
            $this->guard->document($actor, $tenant, DocumentAction::Approve, $extraction);
            $form = $this->forms->createNamed('document_extract_decision', DecisionType::class);
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                return $this->showPage($extraction, $actor, $tenant, null, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            /** @var array<string, mixed> $data */
            $data = $form->getData();
            $this->review->reopen($tenant, $extraction->id, self::version($data), $actor);

            return new Response('', Response::HTTP_SEE_OTHER, ['Location' => $this->url('show', ['id' => $extraction->id->value])]);
        });
    }

    /**
     * `POST <prefix>/{id}/matches/{related}/{decision}` (`confirm` or `reject`, 0.2.1): the reviewer's answer to a
     * three-way match proposal, at the version of the document shown. Access `review` on the document and `view` on
     * the other one (a document the actor may not see answers 404, like a foreign id).
     */
    public function match(Request $request, string $id, string $related, string $decision): Response
    {
        return $this->handle(function () use ($request, $id, $related, $decision): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Review);
            $extraction       = $this->queries->get($tenant, self::id($id));
            $this->guard->document($actor, $tenant, DocumentAction::Review, $extraction);
            $other = $this->queries->get($tenant, self::id($related));
            $this->guard->document($actor, $tenant, DocumentAction::View, $other);
            if (!$this->matcher instanceof ThreeWayMatcher || !$this->matcher->enabled()) {
                throw new ExtractionNotFoundException();
            }
            $form = $this->forms->createNamed('document_extract_decision', DecisionType::class);
            $form->handleRequest($request);
            if (!$form->isSubmitted() || !$form->isValid()) {
                return $this->showPage($extraction, $actor, $tenant, null, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            /** @var array<string, mixed> $data */
            $data = $form->getData();
            $this->matcher->decide($tenant, $extraction->id, self::version($data), $actor, $other->id, $decision === 'confirm' ? MatchDecision::Confirmed : MatchDecision::Rejected);

            return new Response('', Response::HTTP_SEE_OTHER, ['Location' => $this->url('show', ['id' => $extraction->id->value])]);
        });
    }

    /**
     * `GET <prefix>/export/{type}.{format}?table=`: approved extractions of a type.
     */
    public function export(Request $request, string $type, string $format): Response
    {
        return $this->handle(function () use ($request, $type, $format): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Export);
            $table            = (string) $request->query->get('table', 'header');
            $formatter        = $this->exports->formatter($format);
            $subject          = $this->subjectFromQuery($request);
            $docType          = $this->queries->type($type);
            if (!$docType instanceof DocumentTypeInterface || !array_key_exists($table, $docType->csvTables())) {
                throw new ExportRefusedException();
            }
            $exports = $this->exports;
            $audit   = $this->audit;
            $visible = fn (Extraction $e): bool => $this->guard->may($actor, $tenant, DocumentAction::View, $e) && $this->guard->may($actor, $tenant, DocumentAction::Export, $e);

            return new StreamedResponse(static function () use ($exports, $audit, $actor, $tenant, $type, $format, $table, $subject, $visible): void {
                $out = fopen('php://output', 'w');
                if ($out !== false) {
                    $count = $exports->export($tenant, $type, $format, $out, $table, $subject, $visible);
                    fclose($out);
                    $audit->record(AuditEntry::EXPORT, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, null, null, ['document_type' => $type, 'format' => $format, 'table' => $table, 'count' => $count]);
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
     * `POST <prefix>/{id}/link`: link the document to a host record.
     */
    public function link(Request $request, string $id): Response
    {
        return $this->relink($request, $id, true);
    }

    /**
     * `POST <prefix>/{id}/unlink`: unlink the document from a host record.
     */
    public function unlink(Request $request, string $id): Response
    {
        return $this->relink($request, $id, false);
    }

    /**
     * Add, edit or remove a row. The row is addressed by its position at the version the reviewer saw: the opener link
     * carries that version (`?version=`) and the form posts it back, so a list that changed since answers 409
     * `DOCX_003` instead of touching another row. A list or row the document does not have answers 404.
     */
    private function row(Request $request, string $id, string $collection, ?string $index, bool $remove): Response
    {
        return $this->handle(function () use ($request, $id, $collection, $index, $remove): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Review);
            $extraction       = $this->queries->get($tenant, self::id($id));
            $this->guard->document($actor, $tenant, DocumentAction::Review, $extraction);
            // The version first: on a list that changed since, a position may name another row or none.
            $seen = $request->query->get('version');
            if (!$extraction->status->isReviewable() || ($seen !== null && $seen !== (string) $extraction->version)) {
                throw new StaleExtractionException();
            }
            $spec = $this->collections($extraction)[$collection] ?? throw new ExtractionNotFoundException();
            $rows = self::rowsOf($extraction, $collection);
            $at   = $index === null ? null : (int) $index;
            if ($at !== null && !array_key_exists($at, $rows)) {
                throw new ExtractionNotFoundException();
            }
            $params  = ['id' => $extraction->id->value, 'collection' => $collection] + ($at === null ? [] : ['index' => (string) $at]);
            $route   = $remove ? 'row_remove' : ($at === null ? 'row_add' : 'row_edit');
            $options = ['action' => $this->url($route, $params, ['version' => (string) $extraction->version])];
            $initial = ['version' => (string) $extraction->version];
            $row     = $at === null ? [] : (is_array($rows[$at]) ? $rows[$at] : []);
            foreach ($spec['fields'] as $field) {
                $initial[RowType::fieldName($field)] = self::cellOf($row, $field);
            }
            $form = $remove
                ? $this->forms->createNamed('document_extract_row_remove', DecisionType::class, ['version' => (string) $extraction->version], $options)
                : $this->forms->create(RowType::class, $initial, $options + ['fields' => $spec['fields'], 'label_prefix' => self::rowLabelPrefix($extraction, $collection), 'positions' => count($rows) + ($at === null ? 1 : 0)]);
            $form->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                /** @var array<string, mixed> $data */
                $data   = $form->getData();
                $values = [];
                foreach ($spec['fields'] as $field) {
                    $values[$field] = self::nullableString($data[RowType::fieldName($field)] ?? null);
                }
                $position = is_numeric($data['position'] ?? null) ? (int) $data['position'] - 1 : null;
                try {
                    if ($remove) {
                        // @igor-ignore - ReviewService::removeRow() writes the next version through the stateless store; nothing is kept in memory.
                        $this->review->removeRow($tenant, $extraction->id, self::version($data), $actor, $collection, (int) $at);
                    } elseif ($at === null) {
                        // @igor-ignore - ReviewService::addRow() writes the next version through the stateless store; nothing is kept in memory.
                        $this->review->addRow($tenant, $extraction->id, self::version($data), $actor, $collection, $values, $position);
                    } else {
                        $this->review->editRow($tenant, $extraction->id, self::version($data), $actor, $collection, $at, $values, $position);
                    }
                    $landing = $position ?? $at ?? count($rows);

                    // 303 for the full page, 204 + X-Nowo-Redirect inside the dialog (back to the review page, on the row's page).
                    return $this->dialog->redirect($this->url('show', ['id' => $extraction->id->value], [$collection . '_page' => intdiv(max(0, $landing), $this->options->perPage) + 1]), request: $request);
                } catch (InvalidReviewDataException $e) {
                    $form->addError(new FormError($this->trans($e->messageKey())));
                }
            }
            $what    = $this->trans('document_extract.collection.' . $collection);
            $title   = $remove ? 'document_extract.ui.rows.remove_title' : ($at === null ? 'document_extract.ui.rows.add_title' : 'document_extract.ui.rows.edit_title');
            $summary = [];
            if ($remove) {
                foreach ($spec['fields'] as $field) {
                    $summary[] = ['label' => $this->trans(self::rowLabelPrefix($extraction, $collection) . $field), 'value' => self::cellOf($row, $field) ?? '—'];
                }
            }
            $page = new FormPage(
                $this->header($this->label($title, ['%collection%' => $what, '%position%' => (string) ((int) $at + 1)]), $remove ? 'document_extract.ui.rows.remove_intro' : null, [], [new Crumb($this->label('document_extract.ui.index.title'), $this->url('index')), new Crumb($this->label('document_extract.ui.show.crumb'), $this->url('show', ['id' => $extraction->id->value])), new Crumb($this->label($title, ['%collection%' => $what, '%position%' => (string) ((int) $at + 1)]))]),
                $form->createView(),
                $this->label($remove ? 'document_extract.ui.rows.remove' : 'document_extract.ui.rows.save'),
                $this->url('show', ['id' => $extraction->id->value]),
                bundle: FormProfile::DOMAIN,
                layout: $this->options->layout,
                attributes: ['data-testid' => 'document-extract-row-form', 'data-collection' => $collection, 'data-mode' => $remove ? 'remove' : ($at === null ? 'add' : 'edit')],
            );
            $template = $this->dialog->template('@NowoDocumentExtractKitBundle/row.html.twig', '@NowoDocumentExtractKitBundle/_row_fragment.html.twig', $request);

            return $this->dialog->fragment($this->render($template, ['page' => $page, 'summary' => $summary, 'danger' => $remove], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        });
    }

    /**
     * Link or unlink.
     */
    private function relink(Request $request, string $id, bool $link): Response
    {
        return $this->handle(function () use ($request, $id, $link): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Link);
            $extraction       = $this->queries->get($tenant, self::id($id));
            $this->guard->document($actor, $tenant, DocumentAction::Link, $extraction);
            $form = $this->forms->createNamed('document_extract_link', DecisionType::class, null, ['subject' => true, 'subject_visible' => $link]);
            $form->handleRequest($request);
            $data    = $form->isSubmitted() && $form->isValid() ? $form->getData() : null;
            $subject = null;
            if (is_array($data)) {
                try {
                    $subject = new SubjectRef(self::scalar($data['subject_type'] ?? null), self::scalar($data['subject_id'] ?? null));
                } catch (InvalidArgumentException) {
                    $subject = null;
                }
            }
            if (!is_array($data) || !$subject instanceof SubjectRef) {
                return $this->showPage($extraction, $actor, $tenant, null, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            try {
                $link
                    ? $this->review->linkSubject($tenant, $extraction->id, self::version($data), $actor, $subject)
                    : $this->review->unlinkSubject($tenant, $extraction->id, self::version($data), $actor, $subject);
            } catch (InvalidReviewDataException $e) {
                return $this->message('document_extract.ui.message.link_refused', $e, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return new Response('', Response::HTTP_SEE_OTHER, ['Location' => $this->url('show', ['id' => $extraction->id->value])]);
        });
    }

    /**
     * Approve or reject.
     */
    private function decide(Request $request, string $id, bool $approve): Response
    {
        return $this->handle(function () use ($request, $id, $approve): Response {
            [$actor, $tenant] = $this->guard->enter(DocumentAction::Approve);
            $extraction       = $this->queries->get($tenant, self::id($id));
            $this->guard->document($actor, $tenant, DocumentAction::Approve, $extraction);
            $form = $this->forms->createNamed('document_extract_decision', DecisionType::class);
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
     * @param Request|null $request the page request (`?<collection>_page=` of the row tables), null for page 1
     */
    private function showPage(Extraction $extraction, ActorId $actor, TenantId $tenant, ?FormInterface $reviewForm = null, int $status = Response::HTTP_OK, ?Request $request = null): Response
    {
        $canReview = $extraction->status->isReviewable() && $this->guard->may($actor, $tenant, DocumentAction::Review, $extraction);
        $canDecide = $extraction->status->isReviewable() && $this->guard->may($actor, $tenant, DocumentAction::Approve, $extraction);
        $canLink   = !$extraction->isDataPurged() && $this->guard->may($actor, $tenant, DocumentAction::Link, $extraction);
        $values    = $this->values($extraction);
        $items     = [
            new DetailItem($this->label('document_extract.ui.show.status'), $this->trans('document_extract.status.' . $extraction->status->value), badge: self::tone($extraction->status)),
            new DetailItem($this->label('document_extract.ui.show.type'), $this->trans('document_extract.type.' . $extraction->documentType)),
            new DetailItem($this->label('document_extract.ui.show.engine'), $extraction->engine === null ? '—' : $extraction->engine . ($extraction->model === null ? '' : ' (' . $extraction->model . ')')),
            new DetailItem($this->label('document_extract.ui.show.confidence'), $extraction->confidence === null ? '—' : number_format($extraction->confidence * 100, 0) . ' %'),
            new DetailItem($this->label('document_extract.ui.show.uploaded'), $extraction->createdAt->format('Y-m-d H:i')),
        ];
        if ($extraction->duplicateOf instanceof DocumentId) {
            // Only a viewer who may see the earlier upload learns that it exists (with a link); for anyone else the
            // document reads as a first upload, so the notice never reveals someone else's file.
            $earlier = $this->queries->find($tenant, $extraction->duplicateOf);
            if ($earlier instanceof Extraction && $this->guard->may($actor, $tenant, DocumentAction::View, $earlier)) {
                $items[] = new DetailItem($this->label('document_extract.ui.show.duplicate'), $this->trans('document_extract.ui.show.duplicate_of'), $this->url('show', ['id' => $earlier->id->value]), 'warning', ['data-testid' => 'document-extract-duplicate']);
            }
        }
        foreach ($this->queries->siblings($extraction) as $sibling) {
            // The other accounts of the same file, each its own document (only those the viewer may see).
            if ($this->guard->may($actor, $tenant, DocumentAction::View, $sibling)) {
                $items[] = new DetailItem($this->label('document_extract.ui.show.split', ['%part%' => (string) $sibling->splitPart]), $this->trans('document_extract.ui.show.split_open', ['%part%' => (string) $sibling->splitPart]), $this->url('show', ['id' => $sibling->id->value]), 'info', ['data-testid' => 'document-extract-split-' . $sibling->splitPart]);
            }
        }
        foreach ($extraction->partyMatches as $role => $candidates) {
            $labels = [];
            foreach ($candidates as $match) {
                $label = $this->subjectAccess->label($actor, $tenant, $match->subject);
                if ($label !== null) {
                    $labels[] = $label . ' (' . number_format($match->confidence * 100, 0) . ' %, ' . $this->trans('document_extract.reason.' . $match->reason) . ')';
                }
            }
            if ($labels !== []) {
                $items[] = new DetailItem($this->label('document_extract.ui.show.matched', ['%role%' => $this->trans('document_extract.role.' . $role)]), implode(' · ', $labels), attributes: ['data-testid' => 'document-extract-match-' . $role]);
            }
        }
        if ($extraction->decidedAutomatically) {
            $items[] = new DetailItem($this->label('document_extract.ui.show.automatic'), $extraction->reopenUntil instanceof DateTimeImmutable
                ? $this->trans('document_extract.ui.show.automatic_until', ['%date%' => $extraction->reopenUntil->format('Y-m-d H:i')])
                : $this->trans('document_extract.ui.show.automatic_final'), badge: 'info', attributes: ['data-testid' => 'document-extract-automatic']);
        }
        if ($extraction->remoteSkipped !== null) {
            // A neutral note: the local result is shown, a capped remote engine was not called.
            $items[] = new DetailItem($this->label('document_extract.ui.show.remote'), $extraction->remoteRetryAfter instanceof DateTimeImmutable
                ? $this->trans('document_extract.ui.show.remote_skipped_until', ['%reason%' => $extraction->remoteSkipped, '%date%' => $extraction->remoteRetryAfter->format('Y-m-d H:i')])
                : $this->trans('document_extract.ui.show.remote_skipped', ['%reason%' => $extraction->remoteSkipped]), badge: 'neutral', attributes: ['data-testid' => 'document-extract-remote-skipped']);
        }
        if ($extraction->failure !== null) {
            $items[] = new DetailItem($this->label('document_extract.ui.show.failure'), $this->trans('document_extract.failure.' . $extraction->failure) . ($extraction->retryAfter instanceof DateTimeImmutable ? ' — ' . $extraction->retryAfter->format('Y-m-d H:i') : ''));
        }
        if ($extraction->isDataPurged()) {
            $items[] = new DetailItem($this->label('document_extract.ui.show.data'), $this->trans('document_extract.ui.show.data_purged'), badge: 'neutral');
        }
        $subjects = [];
        foreach ($extraction->subjects as $subject) {
            $label = $this->subjectAccess->label($actor, $tenant, $subject);
            if ($label === null) {
                continue;
            }
            $subjects[] = [
                'label'  => $label,
                'unlink' => $canLink ? $this->forms->createNamed('document_extract_link', DecisionType::class, ['version' => (string) $extraction->version, 'subject_type' => $subject->type, 'subject_id' => $subject->id], ['subject' => true, 'action' => $this->url('unlink', ['id' => $extraction->id->value])])->createView() : null,
            ];
        }
        $linkForm = $canLink ? $this->forms->createNamed('document_extract_link', DecisionType::class, ['version' => (string) $extraction->version], ['subject' => true, 'subject_visible' => true, 'action' => $this->url('link', ['id' => $extraction->id->value])])->createView() : null;

        $review    = null;
        $decisions = [];
        if ($canReview) {
            $fields = $this->scalarFields($extraction);
            if (!$reviewForm instanceof FormInterface) {
                $initial = ['version' => (string) $extraction->version];
                foreach ($fields as $path) {
                    $initial[ReviewType::fieldName($path)] = $values[$path] ?? null;
                }
                $reviewForm = $this->forms->create(ReviewType::class, $initial, ['fields' => $fields, 'document_type' => $extraction->documentType, 'action' => $this->url('correct', ['id' => $extraction->id->value])]);
            }
            $review = $reviewForm->createView();
        }
        if ($canDecide) {
            foreach (['approve', 'reject'] as $decision) {
                $decisions[$decision] = $this->forms->createNamed('document_extract_decision', DecisionType::class, ['version' => (string) $extraction->version], ['action' => $this->url($decision, ['id' => $extraction->id->value])])->createView();
            }
        }
        if ($extraction->isReopenable($this->clock->now()) && $this->guard->may($actor, $tenant, DocumentAction::Approve, $extraction)) {
            $decisions['reopen'] = $this->forms->createNamed('document_extract_decision', DecisionType::class, ['version' => (string) $extraction->version], ['action' => $this->url('reopen', ['id' => $extraction->id->value])])->createView();
        }

        $collections = $this->collections($extraction);
        $matches     = $this->matches($extraction, $actor, $tenant);
        $inRows      = $collections === [] ? null : '/\A(?:' . implode('|', array_map(static fn (string $c): string => preg_quote($c, '/'), array_keys($collections))) . ')\.\d+(?:\.|\z)/';
        $rows        = [];
        foreach ($values as $path => $value) {
            if ($inRows !== null && preg_match($inRows, $path) === 1) {
                continue;
            }
            $rows[] = ['path' => $path, 'label' => $this->trans('document_extract.field.' . $extraction->documentType . '.' . self::generic($path)), 'value' => $value, 'confidence' => $extraction->fieldConfidence[$path] ?? null];
        }
        $tables = [];
        foreach ($collections as $collection => $spec) {
            $tables[] = $this->rowTable($extraction, $collection, $spec, $canReview, $request);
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
            'page'       => $page,
            'extraction' => $extraction,
            'issues'     => array_map(fn (Issue $issue): array => ['code' => $issue->code, 'field' => $issue->field, 'error' => $issue->severity === Severity::Error, 'message' => $this->trans('document_extract.issue.' . $issue->code)], $extraction->issues),
            'fields'     => $rows,
            'preview'    => $extraction->isSourcePurged() ? null : $this->url('source', ['id' => $extraction->id->value]),
            // HEIC / HEIF (converted for the engines only) is not shown by browsers: it is a download.
            'preview_kind' => in_array($extraction->source->mediaType, self::INLINE, true) ? (str_starts_with($extraction->source->mediaType, 'image/') ? 'image' : 'pdf') : 'download',
            'review_form'  => $review,
            'row_tables'   => $tables,
            'row_dialog'   => $canReview && $tables !== [] ? self::ROW_DIALOG : null,
            'decisions'    => $decisions,
            'subjects'     => $subjects,
            'link_form'    => $linkForm,
            'matches'      => $matches,
        ], $status);
    }

    /**
     * The three-way match proposals of the review page (0.2.1): only those whose other document the viewer may see,
     * each with its issues (from this document's point of view, each once) and, for a reviewer of a document pending
     * review or approved, the confirm / reject forms at the version shown.
     *
     * @return list<array{id: string, type: string, url: string, decision: string, issues: list<string>, confirm: FormView|null, reject: FormView|null}>
     */
    private function matches(Extraction $extraction, ActorId $actor, TenantId $tenant): array
    {
        $canDecide = in_array($extraction->status, [ExtractionStatus::PendingReview, ExtractionStatus::Approved], true) && $this->guard->may($actor, $tenant, DocumentAction::Review, $extraction);
        $out       = [];
        foreach ($this->matcher?->matchesFor($tenant, $extraction) ?? [] as ['match' => $match, 'related' => $related]) {
            if (!$this->guard->may($actor, $tenant, DocumentAction::View, $related)) {
                continue;
            }
            $issues = [];
            foreach ($match->issuesFor($extraction->id) as $issue) {
                $text = $this->trans('document_extract.match.issue.' . $issue['code']);
                if ($issue['line'] !== null) {
                    $text .= ' — ' . $this->trans('document_extract.match.line', ['%line%' => (string) ($issue['line'] + 1)]);
                }
                if ($issue['related_line'] !== null) {
                    $text .= ' — ' . $this->trans('document_extract.match.related_line', ['%line%' => (string) ($issue['related_line'] + 1)]);
                }
                $issues[$text] = $text;
            }
            $forms = [];
            foreach (['confirm' => MatchDecision::Confirmed, 'reject' => MatchDecision::Rejected] as $name => $decision) {
                $forms[$name] = $canDecide && $match->decision !== $decision
                    ? $this->forms->createNamed('document_extract_decision', DecisionType::class, ['version' => (string) $extraction->version], ['action' => $this->url('match', ['id' => $extraction->id->value, 'related' => $related->id->value, 'decision' => $name])])->createView()
                    : null;
            }
            $out[] = [
                'id'       => $related->id->value,
                'type'     => $this->trans('document_extract.type.' . $related->documentType),
                'url'      => $this->url('show', ['id' => $related->id->value]),
                'decision' => $match->decision->value,
                'issues'   => array_values($issues),
                'confirm'  => $forms['confirm'],
                'reject'   => $forms['reject'],
            ];
        }

        return $out;
    }

    /**
     * Runs a page, mapping the bundle's errors to responses.
     *
     * @param callable(): Response $page
     */
    private function handle(callable $page): Response
    {
        try {
            return $page();
        } catch (ExtractionNotFoundException|ExportRefusedException $e) {
            throw new NotFoundHttpException('Not found.', $e);
        } catch (DomainAccessDenied $e) {
            throw new AccessDeniedHttpException('Access denied.', $e);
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
        if ($e instanceof DocumentExtractKitException) {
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
            if (!str_contains($path, '*')) {
                $out[] = $path;
            }
        }

        return $out;
    }

    /**
     * One page of the rows of a list for the review page: the columns, the visible rows with their cells and, for a
     * reviewer, the add / edit / remove openers of the row dialog (plain links carrying the version shown).
     *
     * @param array{max: int, fields: list<string>} $spec
     *
     * @return array<string, mixed>
     */
    private function rowTable(Extraction $extraction, string $collection, array $spec, bool $canReview, ?Request $request): array
    {
        $all     = self::rowsOf($extraction, $collection);
        $perPage = $this->options->perPage;
        $pages   = max(1, (int) ceil(count($all) / $perPage));
        $page    = min($pages, max(1, $request?->query->getInt($collection . '_page', 1) ?? 1));
        $prefix  = self::rowLabelPrefix($extraction, $collection);
        $what    = $this->trans('document_extract.collection.' . $collection);
        $version = ['version' => (string) $extraction->version];
        $base    = ['id' => $extraction->id->value, 'collection' => $collection];
        $rows    = [];
        foreach (array_slice($all, ($page - 1) * $perPage, $perPage, true) as $index => $row) {
            $row   = is_array($row) ? $row : [];
            $cells = [];
            foreach ($spec['fields'] as $field) {
                $path    = $collection . '.' . $index . '.' . $field;
                $cells[] = ['path' => $path, 'value' => self::cellOf($row, $field), 'confidence' => $extraction->fieldConfidence[$path] ?? null];
            }
            $params = ['%collection%' => $what, '%position%' => (string) ($index + 1)];
            $rows[] = [
                'index'  => $index,
                'cells'  => $cells,
                'edit'   => $canReview ? $this->rowOpener($this->url('row_edit', $base + ['index' => (string) $index], $version), $this->trans('document_extract.ui.rows.edit_title', $params)) : null,
                'remove' => $canReview ? $this->rowOpener($this->url('row_remove', $base + ['index' => (string) $index], $version), $this->trans('document_extract.ui.rows.remove_title', $params)) : null,
            ];
        }
        $add     = $canReview && count($all) < $spec['max'] ? $this->rowOpener($this->url('row_add', $base, $version), $this->trans('document_extract.ui.rows.add_title', ['%collection%' => $what])) : null;
        $pageUrl = fn (int $n): string => $this->url('show', ['id' => $extraction->id->value], [$collection . '_page' => $n]) . '#document-extract-rows-' . $collection;

        return [
            'name'      => $collection,
            'title'     => $what,
            'columns'   => array_map(fn (string $field): string => $this->trans($prefix . $field), $spec['fields']),
            'rows'      => $rows,
            'total'     => count($all),
            'add'       => $add,
            'page'      => $page,
            'pages'     => $pages,
            'prev_href' => $page > 1 ? $pageUrl($page - 1) : null,
            'next_href' => $page < $pages ? $pageUrl($page + 1) : null,
        ];
    }

    /**
     * A row dialog opener (REQ-UI-001 modals rule 8): a plain link (the no-JavaScript path and deep link) with the
     * attributes that open it in the deferred row dialog.
     *
     * @return array{href: string, attrs: array<string, bool|string>}
     */
    private function rowOpener(string $href, string $title): array
    {
        return ['href' => $href, 'attrs' => ThemeExtension::remoteFormOpener(self::ROW_DIALOG, $title, false, $href)];
    }

    /**
     * The editable row lists of the extraction's type (see {@see ReviewService::collections()}).
     *
     * @return array<string, array{max: int, fields: list<string>}>
     */
    private function collections(Extraction $extraction): array
    {
        $type = $this->queries->type($extraction->documentType);

        return $type instanceof DocumentTypeInterface ? $this->review->collections($type) : [];
    }

    /**
     * The rows of a list of the payload (or none).
     *
     * @return list<mixed>
     */
    private static function rowsOf(Extraction $extraction, string $collection): array
    {
        $rows = $extraction->payload[$collection] ?? null;

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * A row value as a string, or null.
     *
     * @param array<array-key, mixed> $row
     */
    private static function cellOf(array $row, string $field): ?string
    {
        $value = $row[$field] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * Translation key prefix of the fields of a row (`document_extract.field.invoice.lines.*.`).
     */
    private static function rowLabelPrefix(Extraction $extraction, string $collection): string
    {
        return 'document_extract.field.' . $extraction->documentType . '.' . $collection . '.*.';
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
        return (string) preg_replace('/\.\d+\./', '.*.', $path);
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
     * @param array<array-key, mixed> $data
     */
    private static function version(array $data): int
    {
        $version = $data['version'] ?? null;

        return is_numeric($version) ? (int) $version : 0;
    }

    /**
     * A form scalar as a string ('' for anything else).
     */
    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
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
            ExtractionStatus::Approved                           => 'success',
            ExtractionStatus::Rejected, ExtractionStatus::Failed => 'danger',
            ExtractionStatus::PendingReview                      => 'warning',
            default                                              => 'info',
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
     * @param array<string, int|string> $query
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
        return $this->translator?->trans($key, $params, FormProfile::DOMAIN) ?? str_replace(array_keys($params), $params, $key);
    }
}
