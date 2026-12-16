<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Document\PartyKeys;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

use function hash;
use function hash_hmac;
use function str_repeat;
use function strlen;

/**
 * Keyed party search keys: HMAC per secret and tenant, normalised input, rotation, fail closed.
 */
#[CoversClass(PartyKeys::class)]
final class PartyKeysTest extends TestCase
{
    public function testKeysAreKeyedPerSecretAndTenantAndNotPlainHashes(): void
    {
        $acme  = new TenantId('acme');
        $party = new Party(taxId: 'b-12.345.678', email: 'Info@Acme.TEST');
        $keys  = self::keys('a')->ofParty($acme, $party);

        self::assertCount(2, $keys);
        self::assertSame(64, strlen($keys[0]));
        self::assertSame(hash_hmac('sha256', "document-extract/party-key/v1\0acme\0B12345678", self::secret('a')), $keys[0]);
        self::assertNotSame(hash('sha256', 'B12345678'), $keys[0], 'never an unsalted hash');
        self::assertNotSame($keys, self::keys('b')->ofParty($acme, $party), 'another secret, other keys');
        self::assertNotSame($keys, self::keys('a')->ofParty(new TenantId('globex'), $party), 'another tenant, other keys');
        self::assertSame([$keys[0]], self::keys('a')->lookup($acme, ' B 1234 5678 '), 'the operator input is normalised the same way');
        self::assertSame('k1', self::keys('a')->keyId());
        self::assertTrue(self::keys('a')->enabled());
    }

    public function testPreviousSecretsStaySearchable(): void
    {
        $acme    = new TenantId('acme');
        $old     = self::keys('a')->ofParty($acme, new Party(taxId: 'B12345678'));
        $rotated = new PartyKeys(self::secret('b'), 'k2', ['k1' => self::secret('a')]);

        self::assertSame('k2', $rotated->keyId());
        self::assertContains($old[0], $rotated->lookup($acme, 'B12345678'));
        self::assertNotContains($old[0], $rotated->ofParty($acme, new Party(taxId: 'B12345678')), 'new rows use the new secret');
    }

    public function testOffWritesNothingAndRefusesSearch(): void
    {
        $off = new PartyKeys();

        self::assertFalse($off->enabled());
        self::assertFalse((new PartyKeys(''))->enabled());
        self::assertSame([], $off->ofParty(new TenantId('acme'), new Party(taxId: 'B12345678')));
        $this->expectException(UnexpectedValueException::class);
        $off->lookup(new TenantId('acme'), 'B12345678');
    }

    public function testAShortSecretFailsWhenBuiltNotAtTheFirstWrite(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('"k1" must be at least 32 bytes');

        new PartyKeys('short');
    }

    public function testAShortPreviousSecretFailsWhenBuilt(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('"k1" must be at least 32 bytes');

        new PartyKeys(self::secret('a'), 'k2', ['k1' => 'short']);
    }

    public function testAPreviousKeyCannotReuseTheCurrentKeyId(): void
    {
        // ZLA-v2-I-1: with one merged map the previous (long) secret hid the short current one.
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('"k1" is both the current and a previous key');

        new PartyKeys('short', 'k1', ['k1' => self::secret('a')]);
    }

    public function testABadKeyIdFailsWhenBuilt(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('key id');

        new PartyKeys(self::secret('a'), 'bad id!');
    }

    public function testOffIgnoresTheOtherSettings(): void
    {
        $off = new PartyKeys(null, 'bad id!', ['k0' => 'short']);

        self::assertFalse($off->enabled());
        self::assertSame([], $off->ofParty(new TenantId('acme'), new Party(taxId: 'B12345678')));
    }

    private static function keys(string $seed): PartyKeys
    {
        return new PartyKeys(self::secret($seed));
    }

    /** A test-only secret, built at runtime. */
    private static function secret(string $seed): string
    {
        return str_repeat($seed, PartyKeys::MIN_SECRET);
    }
}
