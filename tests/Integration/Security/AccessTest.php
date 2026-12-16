<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Security;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ActorResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantResolverInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\AllowAllAccessChecker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DefaultTenantResolver;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\DocumentExtractGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\RoleAccessChecker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\RecordingAuditSink;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function in_array;
use function str_repeat;

/**
 * The web access layer: the role checker, the allow-all checker, the guard (entry point, tenant, page and document
 * checks, audited refusals), the security actor resolver and the default tenant resolver.
 */
#[CoversClass(RoleAccessChecker::class)]
#[CoversClass(AllowAllAccessChecker::class)]
#[CoversClass(DocumentExtractGuard::class)]
#[CoversClass(SecurityActorResolver::class)]
#[CoversClass(DefaultTenantResolver::class)]
final class AccessTest extends TestCase
{
    #[Test]
    public function theRoleCheckerNeedsAnAccessRoleAndAReviewRoleBeyondViewingAndUploading(): void
    {
        $tenant  = new TenantId('default');
        $viewer  = new RoleAccessChecker(self::roles(['ROLE_VIEWER']), ['ROLE_ADMIN', 'ROLE_VIEWER'], ['ROLE_ADMIN']);
        $admin   = new RoleAccessChecker(self::roles(['ROLE_ADMIN']), ['ROLE_ADMIN', 'ROLE_VIEWER'], ['ROLE_ADMIN']);
        $nothing = new RoleAccessChecker(self::roles(['ROLE_USER']), ['ROLE_ADMIN'], ['ROLE_ADMIN']);
        $empty   = new RoleAccessChecker(self::roles(['ROLE_ADMIN']), [], ['ROLE_ADMIN']);
        $actor   = new ActorId('someone');

        foreach (DocumentAction::cases() as $action) {
            $basic = in_array($action, [DocumentAction::View, DocumentAction::Upload], true);
            self::assertSame($basic, $viewer->can($actor, $tenant, $action), $action->value);
            self::assertTrue($admin->can($actor, $tenant, $action), $action->value);
            self::assertFalse($nothing->can($actor, $tenant, $action), $action->value);
            self::assertFalse($empty->can($actor, $tenant, $action), $action->value);
        }
        self::assertTrue((new AllowAllAccessChecker())->can($actor, $tenant, DocumentAction::Erase, self::extraction()));
    }

    #[Test]
    public function theGuardSendsAnonymousVisitorsToTheEntryPoint(): void
    {
        $guard = new DocumentExtractGuard(self::actor(null), self::tenant('default'), new AllowAllAccessChecker(), new Auditor(new RecordingAuditSink()));

        $this->expectException(AccessDeniedException::class);
        $guard->enter(DocumentAction::View);
    }

    #[Test]
    public function theGuardLetsAnonymousVisitorsInOnDemos(): void
    {
        $guard = new DocumentExtractGuard(self::actor(null), self::tenant('demo'), new AllowAllAccessChecker(), new Auditor(new RecordingAuditSink()), true);

        [$actor, $tenant] = $guard->enter(DocumentAction::Upload);

        self::assertSame('anonymous', $actor->value);
        self::assertSame('demo', $tenant->value);
    }

    #[Test]
    public function theGuardAnswersNotFoundWithoutATenant(): void
    {
        $guard = new DocumentExtractGuard(self::actor('alice'), self::tenant(null), new AllowAllAccessChecker(), new Auditor(new RecordingAuditSink()));

        $this->expectException(NotFoundHttpException::class);
        $guard->enter(DocumentAction::View);
    }

    #[Test]
    public function theGuardAuditsRefusedPagesAndDocuments(): void
    {
        $sink    = new RecordingAuditSink();
        $checker = new class implements AccessCheckerInterface {
            public function can(ActorId $actor, TenantId $tenant, DocumentAction $action, ?Extraction $document = null): bool
            {
                return $action !== DocumentAction::Erase && (!$document instanceof Extraction || $action !== DocumentAction::Approve && $document->uploadedBy->value !== 'private');
            }
        };
        $guard            = new DocumentExtractGuard(self::actor('alice'), self::tenant('default'), $checker, new Auditor($sink));
        [$actor, $tenant] = $guard->enter(DocumentAction::View);

        try {
            $guard->enter(DocumentAction::Erase);
            self::fail('Expected a 403.');
        } catch (AccessDeniedHttpException) {
        }
        $guard->document($actor, $tenant, DocumentAction::View, self::extraction());
        $guard->document($actor, $tenant, DocumentAction::Review, self::extraction());
        try {
            $guard->document($actor, $tenant, DocumentAction::Approve, self::extraction());
            self::fail('Expected a 403.');
        } catch (AccessDeniedHttpException) {
        }
        try {
            $guard->document($actor, $tenant, DocumentAction::Review, self::extraction('private'));
            self::fail('Expected a 404.');
        } catch (NotFoundHttpException) {
        }
        self::assertTrue($guard->may($actor, $tenant, DocumentAction::Review));
        self::assertFalse($guard->may($actor, $tenant, DocumentAction::Approve, self::extraction()));

        $denied = $sink->of(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED);
        self::assertSame(['erase', 'approve', 'view'], [$denied[0]->reason, $denied[1]->reason, $denied[2]->reason]);
        self::assertNull($denied[0]->documentId);
        self::assertSame('01936f2a-0000-7000-8000-000000000001', $denied[1]->documentId?->value);
    }

    #[Test]
    public function theActorIsTheSignedInUserExceptReservedOrInvalidIds(): void
    {
        self::assertNull((new SecurityActorResolver())->current());
        $tokens   = new TokenStorage();
        $resolver = new SecurityActorResolver($tokens);
        self::assertNull($resolver->current());

        $tokens->setToken(self::token('alice'));
        self::assertSame('alice', self::actorOf($resolver));
        foreach (['system', 'erased', str_repeat('x', 200)] as $reserved) {
            $tokens->setToken(self::token($reserved));
            self::assertNull($resolver->current(), $reserved);
        }
        // Read on every call: a new token is a new actor (worker mode).
        $tokens->setToken(self::token('bob'));
        self::assertSame('bob', self::actorOf($resolver));
    }

    #[Test]
    public function theDefaultTenantResolverAnswersTheConfiguredTenant(): void
    {
        self::assertSame('default', (new DefaultTenantResolver())->current()->value);
        self::assertSame('acme', (new DefaultTenantResolver('acme'))->current()->value);
    }

    /**
     * @param list<string> $granted
     */
    private static function roles(array $granted): AuthorizationCheckerInterface
    {
        return new class($granted) implements AuthorizationCheckerInterface {
            /**
             * @param list<string> $granted
             */
            public function __construct(private readonly array $granted)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null, mixed $accessDecision = null): bool
            {
                return in_array($attribute, $this->granted, true);
            }
        };
    }

    private static function actor(?string $id): ActorResolverInterface
    {
        return new class($id) implements ActorResolverInterface {
            public function __construct(private readonly ?string $id)
            {
            }

            public function current(): ?ActorId
            {
                return $this->id === null ? null : new ActorId($this->id);
            }
        };
    }

    private static function tenant(?string $id): TenantResolverInterface
    {
        return new class($id) implements TenantResolverInterface {
            public function __construct(private readonly ?string $id)
            {
            }

            public function current(): ?TenantId
            {
                return $this->id === null ? null : new TenantId($this->id);
            }
        };
    }

    private static function actorOf(SecurityActorResolver $resolver): ?string
    {
        return $resolver->current()?->value;
    }

    private static function token(string $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken(new InMemoryUser($user, null), 'main');
    }

    private static function extraction(string $uploader = 'alice'): Extraction
    {
        $at = new DateTimeImmutable('2026-11-24 10:00:00');

        return new Extraction(new DocumentId('01936f2a-0000-7000-8000-000000000001'), new TenantId('default'), 'receipt', ExtractionStatus::PendingReview, new SourceFile('ref/1', 'application/pdf', 10, str_repeat('a', 64), 1), new ActorId($uploader), $at, $at);
    }
}
