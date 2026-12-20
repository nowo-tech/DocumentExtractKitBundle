<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Bearer-token API firewall of the test host (ZNT-L3: the Authorization fence assumes Bearer-style credentials): the
 * token is the user name of the in-memory provider. Test-only; a real host validates a token. Stateless.
 */
final readonly class TestApiTokenHandler implements AccessTokenHandlerInterface
{
    public function getUserBadgeFrom(string $accessToken): UserBadge
    {
        return new UserBadge($accessToken);
    }
}
