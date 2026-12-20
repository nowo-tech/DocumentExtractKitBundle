<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\DependencyInjection;

use LogicException;
use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Nowo\DocumentExtractKitBundle\Bridge\AuditKit\AuditKitAuditSink;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractAuditSinkInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\AuditSinkPass;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\AutoApprovalEnginesPass;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\CsrfProtectionPass;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\RuntimeSettingsPass;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\DependencyInjection\Requirement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * The compiler passes (audit sink switch, CSRF guard of the pages, runtime-settings resolver check) and the build-time
 * requirement check, on bare container builders.
 */
#[CoversClass(AuditSinkPass::class)]
#[CoversClass(AutoApprovalEnginesPass::class)]
#[CoversClass(CsrfProtectionPass::class)]
#[CoversClass(RuntimeSettingsPass::class)]
#[CoversClass(Requirement::class)]
final class CompilerPassesTest extends TestCase
{
    #[Test]
    public function aNonParserAutoApprovalEngineForAHostTypeLogsABuildWarning(): void
    {
        $log = static function (mixed $enabled, mixed $engines, mixed $types = ['expense_note'], bool $define = true): array {
            $container = new ContainerBuilder();
            if ($define) {
                $container->register(AutoApproval::class, AutoApproval::class)->setArguments(['p', 's', 'st', 'i', 'e', 'a', 'c', $enabled, $types, $engines]);
            }
            (new AutoApprovalEnginesPass())->process($container);

            return $container->getCompiler()->getLog();
        };

        $warned = $log(true, ['norma43', 'tesseract', 'openai_compatible'], ['invoice', 'expense_note']);
        self::assertCount(1, $warned);
        self::assertIsString($warned[0]);
        self::assertStringContainsString('[WARNING] nowo_document_extract_kit.auto_approval.engines lists engines that are not bank-file parsers (tesseract, openai_compatible) for document types that are not built in (expense_note)', $warned[0]);
        self::assertCount(1, $log('%env(bool:AUTO)%', ['claude']), 'an env switch may turn it on');
        self::assertSame([], $log(true, ['tesseract', 'claude'], AutoApprovalEnginesPass::BUILT_IN_TYPES), 'built-in types declare their material fields (0.2.1)');
        self::assertSame([], $log(true, AutoApproval::DEFAULT_ENGINES), 'the parsers are fine');
        self::assertSame([], $log(false, ['tesseract']), 'off: nothing to say');
        self::assertSame([], $log(true, '%engines%'), 'not a list');
        self::assertSame([], $log(true, ['tesseract'], '%types%'), 'types not a list');
        self::assertSame([], $log(true, ['tesseract'], ['expense_note'], false), 'no definition');
    }

    #[Test]
    public function theAuditSinkSwitchesToTheActionLogWhenTheRecorderExists(): void
    {
        $container = new ContainerBuilder();
        $container->register(AuditKitAuditSink::class, AuditKitAuditSink::class);
        $container->register('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface', stdClass::class);
        $container->setAlias(DocumentExtractAuditSinkInterface::class, 'log_sink');

        (new AuditSinkPass())->process($container);

        self::assertSame(AuditKitAuditSink::class, (string) $container->getAlias(DocumentExtractAuditSinkInterface::class));
    }

    #[Test]
    public function theAuditKitSinkIsDroppedWithoutTheRecorder(): void
    {
        $container = new ContainerBuilder();
        $container->register(AuditKitAuditSink::class, AuditKitAuditSink::class);
        $container->setAlias(DocumentExtractAuditSinkInterface::class, 'log_sink');

        (new AuditSinkPass())->process($container);

        self::assertFalse($container->hasDefinition(AuditKitAuditSink::class));
        self::assertSame('log_sink', (string) $container->getAlias(DocumentExtractAuditSinkInterface::class));
    }

    #[Test]
    public function theAuditSinkPassIgnoresBuildsWithoutTheAuditKitSink(): void
    {
        $container = new ContainerBuilder();
        $container->register('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface', stdClass::class);

        (new AuditSinkPass())->process($container);

        self::assertFalse($container->hasAlias(DocumentExtractAuditSinkInterface::class));
    }

    #[Test]
    public function theCsrfGuardIgnoresBuildsWithoutThePages(): void
    {
        $container = new ContainerBuilder();
        (new CsrfProtectionPass())->process($container);
        $container->setParameter(CsrfProtectionPass::UI_PARAMETER, false);
        (new CsrfProtectionPass())->process($container);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function theCsrfGuardAcceptsPagesWithFormCsrf(): void
    {
        $container = self::csrf();
        $container->setParameter('form.type_extension.csrf.enabled', true);

        (new CsrfProtectionPass())->process($container);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function theCsrfGuardRefusesPagesWithFormCsrfOff(): void
    {
        $container = self::csrf();
        $container->setParameter('form.type_extension.csrf.enabled', false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('require CSRF protection');
        (new CsrfProtectionPass())->process($container);
    }

    #[Test]
    public function theCsrfGuardRefusesPagesWithoutTheTokenManager(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(CsrfProtectionPass::UI_PARAMETER, true);
        $container->register('form.type_extension.csrf', stdClass::class);

        $this->expectException(LogicException::class);
        (new CsrfProtectionPass())->process($container);
    }

    #[Test]
    public function theCsrfGuardRefusesPagesWithoutTheFormExtension(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(CsrfProtectionPass::UI_PARAMETER, true);
        $container->register('security.csrf.token_manager', stdClass::class);

        $this->expectException(LogicException::class);
        (new CsrfProtectionPass())->process($container);
    }

    #[Test]
    public function theRuntimeCheckPassesWithoutRuntimeSourcesOrWithTheResolver(): void
    {
        $container = new ContainerBuilder();
        (new RuntimeSettingsPass())->process($container);
        $container->setParameter(RuntimeSettingsPass::PARAMETER, false);
        (new RuntimeSettingsPass())->process($container);
        $container->setParameter(RuntimeSettingsPass::PARAMETER, true);
        $container->register('Nowo\RuntimeSettingContract\Contract\RuntimeSettingResolver', stdClass::class);
        (new RuntimeSettingsPass())->process($container);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function theRuntimeCheckRefusesADatabaseSourceWithoutTheResolver(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter(RuntimeSettingsPass::PARAMETER, true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('runtime-setting resolver is missing');
        (new RuntimeSettingsPass())->process($container);
    }

    #[Test]
    public function aMetRequirementPassesAndAMissingOneFailsTheBuild(): void
    {
        Requirement::check(true, 'never');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('needs nowo-tech/ui-kit-bundle');
        Requirement::check(false, 'nowo_document_extract_kit.ui.enabled needs nowo-tech/ui-kit-bundle.');
    }

    private static function csrf(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter(CsrfProtectionPass::UI_PARAMETER, true);
        $container->register('security.csrf.token_manager', stdClass::class);
        $container->register('form.type_extension.csrf', stdClass::class);

        return $container;
    }
}
