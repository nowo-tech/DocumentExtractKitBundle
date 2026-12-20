<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use DateTimeImmutable;
use DateTimeZone;

use function base64_decode;
use function base64_encode;
use function preg_match;
use function rtrim;
use function strlen;
use function strtr;

/**
 * Keyset position of a list of extractions ordered newest first: the creation time (UTC, seconds) and the id of the
 * last row of the previous page. Its token is opaque to clients (base64url); a token that does not decode to exactly
 * this shape is refused, so a cursor never carries anything else into a query.
 */
final readonly class ListCursor
{
    /** Date format of the token (UTC). */
    private const DATE = 'Y-m-d H:i:s';

    /** Longest token accepted. */
    private const MAX_TOKEN = 128;

    /**
     * The position after `$createdAt` / `$id`.
     */
    public function __construct(public DateTimeImmutable $createdAt, public DocumentId $id)
    {
    }

    /**
     * The position after an extraction.
     */
    public static function after(Extraction $extraction): self
    {
        return new self($extraction->createdAt, $extraction->id);
    }

    /**
     * The opaque token.
     */
    public function token(): string
    {
        // `@<timestamp>` is UTC.
        $text = (new DateTimeImmutable('@' . $this->createdAt->getTimestamp()))->format(self::DATE) . '|' . $this->id->value;

        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }

    /**
     * The position of a token, or null when it is not one.
     */
    public static function fromToken(string $token): ?self
    {
        if ($token === '' || strlen($token) > self::MAX_TOKEN || preg_match('/\A[A-Za-z0-9_-]+\z/D', $token) !== 1) {
            return null;
        }
        $text = base64_decode(strtr($token, '-_', '+/'), true);
        if ($text === false || preg_match('/\A(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\z/D', $text, $m) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!' . self::DATE, $m[1], new DateTimeZone('UTC'));
        if ($date === false || $date->format(self::DATE) !== $m[1]) {
            return null;
        }

        return new self($date, new DocumentId($m[2]));
    }
}
