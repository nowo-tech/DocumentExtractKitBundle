<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller;

use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * An RFC 9457 problem of the REST API (`application/problem+json`): HTTP status, a stable `code` (the bundle's
 * `DOCX_00n` or an API code), an optional static `reason` and a static `detail`. Nothing of the request (no value, no
 * file name, no key) and nothing internal (no exception message, no class) ever goes into it. Thrown by the API
 * controller while reading a request, answered by {@see self::response()}.
 */
final class ApiProblem extends RuntimeException
{
    /** Media type of the answer. */
    public const MEDIA_TYPE = 'application/problem+json';

    /** No `Authorization` header, or no signed-in actor. */
    public const UNAUTHORIZED = 'unauthorized';

    /** A malformed request (body, query or header). */
    public const INVALID_REQUEST = 'invalid_request';

    /** A body that is not JSON. */
    public const UNSUPPORTED_MEDIA_TYPE = 'unsupported_media_type';

    /** A body larger than the endpoint accepts. */
    public const TOO_LARGE = 'too_large';

    /** A write without `If-Match: "v<version>"`. */
    public const PRECONDITION_REQUIRED = 'precondition_required';

    /** The host rate limiter refused the request. */
    public const RATE_LIMITED = 'rate_limited';

    /** Static details: code => sentence (every code the API answers; the OpenAPI file lists the same). */
    public const DETAILS = [
        self::UNAUTHORIZED           => 'Authentication is required.',
        self::INVALID_REQUEST        => 'The request is not valid.',
        self::UNSUPPORTED_MEDIA_TYPE => 'The request body must be JSON.',
        self::TOO_LARGE              => 'The request body is too large.',
        self::PRECONDITION_REQUIRED  => 'Send If-Match with the ETag of the version you read.',
        self::RATE_LIMITED           => 'Too many requests; retry later.',
        'DOCX_001'                   => 'The document was refused at intake.',
        'DOCX_002'                   => 'Not found.',
        'DOCX_003'                   => 'The document changed or is not in a state for this action; read it again.',
        'DOCX_004'                   => 'The corrections do not fit the document type.',
        'DOCX_007'                   => 'Not found.',
        'DOCX_008'                   => 'Access denied.',
        'CONFLICT_001'               => 'A concurrent change got in the way; nothing was saved. Retry.',
        'CONFLICT_002'               => 'A concurrent change got in the way after part of the change was saved; read the document again.',
    ];

    /** Titles by status. */
    private const TITLES = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        409 => 'Conflict',
        413 => 'Content Too Large',
        415 => 'Unsupported Media Type',
        422 => 'Unprocessable Content',
        428 => 'Precondition Required',
        429 => 'Too Many Requests',
    ];

    /**
     * @param int $status HTTP status
     * @param string $problemCode stable code
     * @param string|null $reason static reason (intake refusal reason)
     * @param array<string, string> $headers extra answer headers (`Retry-After`, `X-Conflict-Code`)
     */
    public function __construct(
        public readonly int $status,
        public readonly string $problemCode,
        public readonly ?string $reason = null,
        public readonly array $headers = [],
    ) {
        parent::__construct('API problem ' . $problemCode . '.');
    }

    /**
     * The static detail sentence of a code.
     */
    public static function detail(string $code): string
    {
        return self::DETAILS[$code] ?? 'The request could not be completed.';
    }

    /**
     * The problem answer.
     */
    public function response(): JsonResponse
    {
        $body = [
            'type'   => 'about:blank',
            'title'  => self::TITLES[$this->status] ?? 'Error',
            'status' => $this->status,
            'code'   => $this->problemCode,
            'detail' => self::detail($this->problemCode),
        ];
        if ($this->reason !== null) {
            $body['reason'] = $this->reason;
        }
        $response = new JsonResponse($body, $this->status, ['Content-Type' => self::MEDIA_TYPE] + $this->headers + DocumentExtractApiController::HEADERS);
        $response->setEncodingOptions(JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $response;
    }
}
