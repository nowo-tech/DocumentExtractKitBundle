<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Security;

use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\AllowAllAccessChecker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DocumentExtractGuard;
use Nowo\DocumentExtractKitBundle\Tests\Integration\Ui\UiTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * Demo hosts (`access_checker: allow_all` + `allow_unauthenticated`): anonymous visitors use the pages as `anonymous`;
 * a host tenant resolver without a tenant answers 404.
 */
#[CoversClass(AllowAllAccessChecker::class)]
#[CoversClass(DocumentExtractGuard::class)]
#[CoversClass(ServiceDefinitions::class)]
final class DemoAccessTest extends UiTestCase
{
    #[Test]
    public function anonymousVisitorsUseTheDemoPages(): void
    {
        $this->ui(['security' => ['access_checker' => 'allow_all', 'allow_unauthenticated' => true]]);
        self::assertInstanceOf(AllowAllAccessChecker::class, $this->container()->get(AccessCheckerInterface::class));
        $this->seed(1, uploader: 'anonymous');

        $crawler = $this->get('/document-extract');
        self::assertSame(200, $this->code());
        self::assertCount(1, $crawler->filter('[data-testid="document-extract-row-link"]'));

        $this->get('/document-extract/' . self::docId(1)->value . '/source');
        self::assertSame('anonymous', $this->audit()->of(AuditEntry::SOURCE_VIEW)[0]->actor->value);
    }

    #[Test]
    public function aRequestWithoutTenantAnswersNotFound(): void
    {
        $this->ui(['tenant' => ['resolver' => 'test.tenant_resolver']]);
        $this->seed(1, tenant: 'acme');
        $this->login('admin');

        $this->get('/document-extract');
        self::assertSame(404, $this->code());

        $this->browser->request('GET', '/document-extract', server: ['HTTP_X_TENANT' => 'acme']);
        self::assertSame(200, $this->code());
    }
}
