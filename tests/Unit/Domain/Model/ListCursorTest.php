<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Model;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\DocumentExtractKitBundle\Domain\Model\ListCursor;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function rtrim;
use function str_repeat;
use function strtr;

/**
 * The opaque keyset token of the API list.
 */
#[CoversClass(ListCursor::class)]
final class ListCursorTest extends TestCase
{
    public function testATokenRoundTripsInUtc(): void
    {
        $cursor = ListCursor::after(Extractions::make(7, createdAt: '2026-01-02 03:04:05'));
        $token  = $cursor->token();

        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $token);
        $back = ListCursor::fromToken($token);
        self::assertNotNull($back);
        self::assertSame('2026-01-02 03:04:05', $back->createdAt->format('Y-m-d H:i:s'));
        self::assertSame(SequentialIdGenerator::id(7)->value, $back->id->value);
        self::assertSame('2026-01-02 02:04:05', (new ListCursor(new DateTimeImmutable('2026-01-02 03:04:05+01:00'), $back->id))->createdAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    public function testAnythingElseIsRefused(): void
    {
        $id = SequentialIdGenerator::id(1)->value;
        foreach (['', str_repeat('a', 129), 'a+b', self::token('2026-01-02 03:04:05'), self::token('2026-02-30 03:04:05|' . $id), self::token('2026-01-02 03:04:05|' . $id . ' '), "\xff"] as $token) {
            self::assertNull(ListCursor::fromToken($token), $token);
        }
        self::assertNotNull(ListCursor::fromToken(self::token('2026-01-02 03:04:05|' . $id)));
    }

    private static function token(string $text): string
    {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }
}
