<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Console;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\ConsoleValue;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\EnginesCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\ExportCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\IntakeCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\MaintenanceCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\MaskCardsCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\PersonalDataCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\ProcessCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\SettingsCommand;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Command\TenantOption;
use Nowo\DocumentExtractKitBundle\Tests\Integration\KernelTestCase;
use Nowo\DocumentExtractKitBundle\Tests\Integration\Ui\ReviewPagesTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;

use function dirname;
use function file_get_contents;
use function json_decode;
use function json_encode;
use function str_repeat;
use function substr;
use function sys_get_temp_dir;
use function unlink;

/**
 * Every console command on the test database: intake with subjects and a retry key, process, maintenance, engines,
 * settings, export and the personal-data scopes, with and without a required tenant.
 */
#[CoversClass(IntakeCommand::class)]
#[CoversClass(ProcessCommand::class)]
#[CoversClass(MaintenanceCommand::class)]
#[CoversClass(EnginesCommand::class)]
#[CoversClass(SettingsCommand::class)]
#[CoversClass(ExportCommand::class)]
#[CoversClass(PersonalDataCommand::class)]
#[CoversClass(TenantOption::class)]
#[CoversClass(MaskCardsCommand::class)]
#[CoversClass(ConsoleValue::class)]
final class CommandsTest extends KernelTestCase
{
    #[Test]
    public function intakeTakesAFileInWithSubjectsAndARetryKey(): void
    {
        $this->boot(['subject_access' => 'test.subject_access']);
        $file  = dirname(__DIR__, 2) . '/Fixtures/Files/norma43.txt';
        $input = ['file' => $file, '--type' => 'bank_statement', '--subject' => ['customer:7', 'project:a:b'], '--idempotency-key' => 'run-1', '--actor' => 'ops'];

        $first = $this->command('nowo:document-extract:intake', $input);
        self::assertSame(0, $first->getStatusCode(), $first->getDisplay());
        self::assertMatchesRegularExpression('/\A[0-9a-f-]{36} [a-z_]+\n\z/', $first->getDisplay());
        $second = $this->command('nowo:document-extract:intake', $input);
        self::assertSame(substr($first->getDisplay(), 0, 36), substr($second->getDisplay(), 0, 36), 'the same retry key returns the same extraction');

        $stored = $this->store()->search(new TenantId('default'), [], null, null, 0, 10);
        self::assertCount(1, $stored);
        self::assertSame('cli:ops', $stored[0]->uploadedBy->value);
        self::assertTrue($stored[0]->hasSubject(new SubjectRef('customer', '7')));
        self::assertTrue($stored[0]->hasSubject(new SubjectRef('project', 'a:b')));
        self::assertSame('run-1', $stored[0]->idempotencyKey);
    }

    #[Test]
    public function intakeRefusalsAndMalformedInputAreReported(): void
    {
        $this->boot(['subject_access' => 'test.subject_access']);
        $file = dirname(__DIR__, 2) . '/Fixtures/Files/norma43.txt';

        $tester = $this->command('nowo:document-extract:intake', ['file' => $file, '--type' => 'passport']);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Refused: document_type', $tester->getDisplay());

        $tester = $this->command('nowo:document-extract:intake', ['file' => $file, '--type' => 'bank_statement', '--subject' => ['customer:locked']]);
        self::assertStringContainsString('Refused: subject', $tester->getDisplay());

        $tester = $this->command('nowo:document-extract:intake', ['file' => $file, '--type' => 'bank_statement', '--subject' => ['customer']]);
        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('A --subject is type:id.', $tester->getDisplay());

        $tester = $this->command('nowo:document-extract:intake', ['file' => $file, '--type' => 'bank_statement', '--tenant' => "bad\x01tenant"]);
        self::assertSame(2, $tester->getStatusCode());
        self::assertSame(0, $this->store()->count(new TenantId('default'), [], null, null));
    }

    #[Test]
    public function aRequiredTenantMustBeNamedOnEveryTenantCommand(): void
    {
        $this->boot(['tenant' => ['required' => true, 'resolver' => 'test.tenant_resolver']]);
        $file = dirname(__DIR__, 2) . '/Fixtures/Files/norma43.txt';

        foreach ([
            ['nowo:document-extract:intake', ['file' => $file, '--type' => 'bank_statement']],
            ['nowo:document-extract:engines', []],
            ['nowo:document-extract:settings', []],
            ['nowo:document-extract:export', ['type' => 'receipt', '-o' => sys_get_temp_dir() . '/nowo-docx-export.json']],
            ['nowo:document-extract:personal-data', ['scope' => 'tenant', '--erase' => true]],
        ] as [$name, $input]) {
            $tester = $this->command($name, $input);
            self::assertSame(2, $tester->getStatusCode(), $name);
            self::assertStringContainsString('The --tenant option is required.', $tester->getDisplay(), $name);
        }
        $tester = $this->command('nowo:document-extract:intake', ['file' => $file, '--type' => 'bank_statement', '--tenant' => 'acme']);
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(1, $this->store()->count(new TenantId('acme'), [], null, null));
        self::assertNotNull($this->kernel);
        $application = new Application($this->kernel);
        foreach (['intake', 'engines', 'settings', 'export', 'personal-data'] as $name) {
            self::assertStringEndsWith('(required)', $application->find('nowo:document-extract:' . $name)->getDefinition()->getOption('tenant')->getDescription(), $name);
        }
    }

    #[Test]
    public function processRunsAWaitingDocument(): void
    {
        $this->boot();
        $this->seed(1, ExtractionStatus::Queued, 'bank_statement', content: (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Files/norma43.txt'), mediaType: 'text/plain');

        $tester = $this->command('nowo:document-extract:process', ['id' => self::docId(1)->value]);
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame("pending_review\n", $tester->getDisplay());
        self::assertSame(ExtractionStatus::PendingReview, $this->store()->find(self::docId(1))?->status);

        $tester = $this->command('nowo:document-extract:process', ['id' => self::docId(1)->value]);
        self::assertStringContainsString('Not waiting', $tester->getDisplay());

        $tester = $this->command('nowo:document-extract:process', ['id' => 'nope']);
        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('Invalid id.', $tester->getDisplay());
    }

    #[Test]
    public function maskCardsRewritesOldRowsInResumableBatches(): void
    {
        $this->boot();
        $table = $this->service(TableNames::class, TableNames::class)->extraction();
        foreach ([1, 2, 3] as $n) {
            $this->seed($n, payload: ['note' => 'x'], tenant: $n === 3 ? 'other' : 'default');
            $this->connection()->update($table, ['payload' => '{"note":"Card 4111111111111111"}'], ['id' => self::docId($n)->value]);
        }

        $dry = $this->command('nowo:document-extract:mask-cards', ['--dry-run' => true, '--batch' => '1', '--max-batches' => '1']);
        self::assertSame(0, $dry->getStatusCode());
        self::assertSame('Dry run over 1 row(s): 1 to rewrite, 0 already masked, 0 changed meanwhile (skipped), 0 unreadable. Stopped at --max-batches: resume with --after=' . self::docId(1)->value . "\n", $dry->getDisplay());
        self::assertStringContainsString('4111111111111111', $this->payloadColumn($table, 1));

        $one = $this->command('nowo:document-extract:mask-cards', ['--tenant' => 'other']);
        self::assertSame("Scanned 1 row(s): 1 rewritten, 0 already masked, 0 changed meanwhile (skipped), 0 unreadable.\n", $one->getDisplay());
        $rest = $this->command('nowo:document-extract:mask-cards', ['--after' => self::docId(1)->value, '--batch' => '1'], verbose: true);
        self::assertStringContainsString('Batch 1: 1 row(s), 1 masked; resume with --after=' . self::docId(2)->value, $rest->getDisplay());
        self::assertStringContainsString('Scanned 2 row(s): 1 rewritten, 1 already masked', $rest->getDisplay());
        self::assertStringNotContainsString('4111111111111111', $this->payloadColumn($table, 2));

        $bad = $this->command('nowo:document-extract:mask-cards', ['--after' => 'nope']);
        self::assertSame(2, $bad->getStatusCode());
        self::assertStringContainsString('--after must be an extraction id.', $bad->getDisplay());
        self::assertSame(2, $this->command('nowo:document-extract:mask-cards', ['--tenant' => str_repeat('t', 200)])->getStatusCode());
    }

    #[Test]
    public function maintenancePurgesAndRequeues(): void
    {
        $this->boot();
        $this->seed(1, ExtractionStatus::Rejected, extra: ['sourcePurgeAfter' => new DateTimeImmutable('2026-11-01 00:00:00')]);

        $tester = $this->command('nowo:document-extract:maintain', ['--limit' => '0', '--stalled-minutes' => 'x']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame("Purged 1 source file(s) and the data of 0 document(s); re-queued 0 document(s); forgot 0 retry key(s).\n", $tester->getDisplay());
        self::assertTrue($this->store()->find(self::docId(1))?->isSourcePurged());
    }

    #[Test]
    public function enginesAndSettingsListTheEffectiveConfiguration(): void
    {
        $this->boot(['remote' => ['enabled' => true], 'engines' => ['anthropic' => ['enabled' => true, 'api_key' => 'sk-ant-REDACTED-TEST', 'region' => 'eu', 'retention' => '30d']], 'export' => ['csv_delimiter' => 'tab']]);

        $engines = $this->command('nowo:document-extract:engines', ['--tenant' => 'acme'])->getDisplay();
        self::assertMatchesRegularExpression('/anthropic\s+\|\s+remote\s+\|\s+yes\s+\|\s+no\s+\|\s+eu\s+\|\s+30d/', $engines);
        self::assertMatchesRegularExpression('/norma43\s+\|\s+parser\s+\|\s+yes/', $engines);
        self::assertStringContainsString('Remote engines: enabled', $engines);

        $settings = $this->command('nowo:document-extract:settings')->getDisplay();
        self::assertMatchesRegularExpression('/anthropic_api_key\s+\|\s+string\s+\|\s+\(none\)\s+\|\s+yes\s+\|\s+no\s+\|\s+\(set\)/', $settings);
        self::assertMatchesRegularExpression('/csv_delimiter\s+\|.*\|\s+tab\s+\|/', $settings);
        self::assertStringNotContainsString('REDACTED', $settings);

        $this->boot();
        self::assertStringContainsString('Remote engines: disabled', $this->command('nowo:document-extract:engines')->getDisplay());
        self::assertMatchesRegularExpression('/anthropic_api_key.*\(not set\)/', $this->command('nowo:document-extract:settings')->getDisplay());
        self::assertSame(2, $this->command('nowo:document-extract:engines', ['--tenant' => "bad\x01tenant"])->getStatusCode());
        self::assertSame(2, $this->command('nowo:document-extract:settings', ['--tenant' => "bad\x01tenant"])->getStatusCode());
    }

    #[Test]
    public function enginesListsTheExternalProgramsAndChecksThem(): void
    {
        $this->boot(['engines' => ['memory_limit' => 0, 'prlimit' => '/nonexistent/prlimit', 'pdf_info' => ['binary' => '/nonexistent/pdfinfo'], 'pdf_text' => ['binary' => '/bin/sh'], 'tesseract' => ['binary' => '/bin/sh', 'pdftoppm' => '/']]]);

        $listed = $this->command('nowo:document-extract:engines');
        self::assertSame(0, $listed->getStatusCode(), 'listing alone never fails');
        $display = $listed->getDisplay();
        self::assertMatchesRegularExpression('#pdfinfo\s+\|\s+/nonexistent/pdfinfo\s+\|\s+NO\s+\|\s+PDF page count at intake#', $display);
        self::assertMatchesRegularExpression('#pdftotext\s+\|\s+/bin/sh\s+\|\s+yes\s+\|#', $display);
        self::assertMatchesRegularExpression('#pdftoppm\s+\|\s+/\s+\|\s+NO\s+\|#', $display, 'a directory is not a program');
        self::assertMatchesRegularExpression('#prlimit\s+\|\s+/nonexistent/prlimit\s+\|\s+no \(not needed\)\s+\|#', $display);
        self::assertStringContainsString('External programs missing: pdfinfo, pdftoppm.', $display);
        self::assertSame(1, $this->command('nowo:document-extract:engines', ['--check' => true])->getStatusCode());

        $this->boot(['engines' => ['memory_limit' => 268435456, 'prlimit' => '/nonexistent/prlimit', 'pdf_info' => ['binary' => '/bin/sh'], 'pdf_text' => ['binary' => '/bin/sh'], 'tesseract' => ['binary' => '/bin/sh', 'pdftoppm' => '/bin/sh']]]);
        $limited = $this->command('nowo:document-extract:engines', ['--check' => true]);
        self::assertSame(1, $limited->getStatusCode(), 'prlimit is needed while memory_limit is set');
        self::assertStringContainsString('External programs missing: prlimit.', $limited->getDisplay());

        // ZLA-v4-I-2: the file size cap of the PDF copy for remote engines needs prlimit too.
        $this->boot(['remote' => ['enabled' => true], 'engines' => ['memory_limit' => 0, 'prlimit' => '/nonexistent/prlimit', 'pdf_info' => ['binary' => '/bin/sh'], 'pdf_text' => ['binary' => '/bin/sh'], 'tesseract' => ['binary' => '/bin/sh', 'pdftoppm' => '/bin/sh'], 'pdf_pages' => ['pdfseparate' => '/bin/sh', 'pdfunite' => '/bin/sh']]]);
        $remote = $this->command('nowo:document-extract:engines', ['--check' => true]);
        self::assertSame(1, $remote->getStatusCode(), 'prlimit is needed while remote engines are on');
        self::assertStringContainsString('External programs missing: prlimit.', $remote->getDisplay());

        $this->boot(['engines' => ['memory_limit' => 0, 'pdf_info' => ['binary' => '/bin/sh'], 'pdf_text' => ['binary' => '/bin/sh'], 'tesseract' => ['binary' => '/bin/sh', 'pdftoppm' => '/bin/sh']]]);
        $healthy = $this->command('nowo:document-extract:engines', ['--check' => true]);
        self::assertSame(0, $healthy->getStatusCode());
        self::assertStringContainsString('External programs: all found.', $healthy->getDisplay());
    }

    #[Test]
    public function enginesListsTheLibheifProgramsAndGatesOnTheMinimumVersion(): void
    {
        // ZNT-L1: fixture scripts with a known output stand in for prlimit and heif-convert; the runner's own
        // programs (and whatever versions they print) play no part.
        $bin     = dirname(__DIR__, 2) . '/Fixtures/bin';
        $prlimit = $bin . '/fake-prlimit';
        $base    = ['memory_limit' => 0, 'prlimit' => $prlimit, 'pdf_info' => ['binary' => '/bin/sh'], 'pdf_text' => ['binary' => '/bin/sh'], 'tesseract' => ['binary' => '/bin/sh', 'pdftoppm' => '/bin/sh']];
        $heic    = static fn (string $convert, array $extra = []): array => ['engines' => $base + ['heic' => ['enabled' => true, 'heif_info' => '/bin/sh', 'heif_convert' => $bin . '/' . $convert] + $extra]];

        // No version next to "libheif" (the other number it prints is ignored): unknown, below the default minimum.
        $this->boot($heic('fake-heif-convert-silent'));
        $below   = $this->command('nowo:document-extract:engines', ['--check' => true]);
        $display = $below->getDisplay();
        self::assertSame(1, $below->getStatusCode());
        self::assertMatchesRegularExpression('#heif-info\s+\|\s+/bin/sh\s+\|\s+yes\s+\|\s+reads the size of HEIC#', $display);
        self::assertMatchesRegularExpression('#heif-convert\s+\|\s+\S+/fake-heif-convert-silent\s+\|\s+yes\s+\|#', $display);
        self::assertMatchesRegularExpression('#prlimit\s+\|\s+\S+/fake-prlimit\s+\|\s+yes\s+\|#', $display);
        self::assertStringContainsString('libheif: unknown (below engines.heic.min_libheif: HEIC conversion is off)', $display);

        $this->boot($heic('fake-heif-convert-1.21.2'));
        $old = $this->command('nowo:document-extract:engines', ['--check' => true]);
        self::assertSame(1, $old->getStatusCode(), 'below the default minimum (1.22.0)');
        self::assertStringContainsString('libheif: 1.21.2 (below engines.heic.min_libheif: HEIC conversion is off)', $old->getDisplay());

        $this->boot($heic('fake-heif-convert-1.22.1'));
        $current = $this->command('nowo:document-extract:engines', ['--check' => true]);
        self::assertSame(0, $current->getStatusCode());
        self::assertStringContainsString('libheif: 1.22.1 (allowed)', $current->getDisplay());

        $this->boot($heic('fake-heif-convert-silent', ['min_libheif' => null]));
        $allowed = $this->command('nowo:document-extract:engines', ['--check' => true]);
        self::assertSame(0, $allowed->getStatusCode());
        self::assertStringContainsString('libheif: unknown (allowed)', $allowed->getDisplay());

        $this->boot(['engines' => ['prlimit' => '/nonexistent/prlimit', 'heic' => ['enabled' => true, 'heif_info' => '/nonexistent/heif-info', 'heif_convert' => '/nonexistent/heif-convert', 'min_libheif' => null]] + $base]);
        $missing = $this->command('nowo:document-extract:engines', ['--check' => true]);
        self::assertSame(1, $missing->getStatusCode());
        self::assertStringContainsString('External programs missing: prlimit, heif-info, heif-convert.', $missing->getDisplay());
    }

    #[Test]
    public function exportWritesApprovedDocumentsToAFile(): void
    {
        $this->boot();
        $this->seed(1, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt('10.00'));
        $this->seed(2, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt('20.00'), tenant: 'acme');
        $path = sys_get_temp_dir() . '/nowo-docx-export.csv';

        $tester = $this->command('nowo:document-extract:export', ['type' => 'receipt', 'format' => 'csv', '--table' => 'header', '-o' => $path]);
        self::assertSame(0, $tester->getStatusCode());
        $csv = (string) file_get_contents($path);
        self::assertStringContainsString('10.00', $csv);
        self::assertStringNotContainsString('20.00', $csv);

        $tester = $this->command('nowo:document-extract:export', ['type' => 'receipt', '--tenant' => 'acme', '-o' => $path]);
        self::assertSame(0, $tester->getStatusCode());
        self::assertIsArray(json_decode((string) file_get_contents($path), true));
        self::assertStringContainsString('20.00', (string) file_get_contents($path));
        unlink($path);

        $tester = $this->command('nowo:document-extract:export', ['type' => 'passport', '-o' => $path]);
        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('Unknown type, format or table.', $tester->getDisplay());

        $tester = $this->command('nowo:document-extract:export', ['type' => 'receipt', '-o' => sys_get_temp_dir() . '/missing-dir/x/out.json']);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('The output cannot be opened.', $tester->getDisplay());
    }

    #[Test]
    public function personalDataIsExportedPerActorSubjectAndParty(): void
    {
        $this->boot();
        $this->seed(1, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt(), subjects: [new SubjectRef('customer', '7')], uploader: 'alice');
        $this->seed(2, payload: ReviewPagesTest::receipt(), uploader: 'bob');

        $actor = json_decode($this->command('nowo:document-extract:personal-data', ['scope' => 'actor', 'value' => 'alice'])->getDisplay(), true);
        self::assertIsArray($actor);
        self::assertCount(1, $actor);
        self::assertIsArray($actor[0] ?? null);
        self::assertSame(self::docId(1)->value, $actor[0]['document_id'] ?? null);

        $subject = json_decode($this->command('nowo:document-extract:personal-data', ['scope' => 'subject', 'value' => 'customer:7'])->getDisplay(), true);
        self::assertIsArray($subject);
        self::assertCount(1, $subject);

        $party = json_decode($this->command('nowo:document-extract:personal-data', ['scope' => 'party', 'value' => 'B12345674'])->getDisplay(), true);
        self::assertIsArray($party);
        self::assertCount(2, $party);
    }

    #[Test]
    public function personalDataIsErasedPerActorSubjectDocumentAndTenant(): void
    {
        $this->boot();
        $this->seed(1, ExtractionStatus::Approved, payload: ReviewPagesTest::receipt(), subjects: [new SubjectRef('customer', '7')], uploader: 'alice');
        $this->seed(2, payload: ReviewPagesTest::receipt(), uploader: 'bob');
        $this->seed(3, uploader: 'carol');
        $this->seed(4, tenant: 'acme');

        $this->seed(5, tenant: 'acme', uploader: 'bob');
        $tester = $this->command('nowo:document-extract:personal-data', ['scope' => 'actor', 'value' => 'bob', '--erase' => true]);
        self::assertSame("Erased the actor on 1 extraction(s).\n", $tester->getDisplay());
        self::assertSame('bob', $this->store()->find(self::docId(5))?->uploadedBy->value, 'one tenant unless --all-tenants');
        $tester = $this->command('nowo:document-extract:personal-data', ['scope' => 'actor', 'value' => 'bob', '--erase' => true, '--all-tenants' => true]);
        self::assertSame("Erased the actor on 1 extraction(s).\n", $tester->getDisplay());
        self::assertSame('erased', $this->store()->find(self::docId(5))?->uploadedBy->value);
        self::assertSame('erased', $this->store()->find(self::docId(2))?->uploadedBy->value);

        $tester = $this->command('nowo:document-extract:personal-data', ['scope' => 'subject', 'value' => 'customer:7', '--erase' => true, '--by' => 'dpo']);
        self::assertSame("Erased or unlinked 1 document(s).\n", $tester->getDisplay());

        $tester = $this->command('nowo:document-extract:personal-data', ['scope' => 'document', 'value' => self::docId(3)->value, '--erase' => true]);
        self::assertSame("Erased.\n", $tester->getDisplay());
        self::assertNull($this->store()->find(self::docId(3)));

        $tester = $this->command('nowo:document-extract:personal-data', ['scope' => 'tenant', '--tenant' => 'acme', '--erase' => true]);
        self::assertSame("Erased 2 document(s).\n", $tester->getDisplay());
        self::assertSame(0, $this->store()->count(new TenantId('acme'), [], null, null));
    }

    #[Test]
    public function personalDataRefusesMalformedRequests(): void
    {
        $this->boot();

        foreach ([
            ['scope' => 'nobody', 'value' => 'x'],
            ['scope' => 'actor'],
            ['scope' => 'party', 'value' => 'B12345674', '--erase' => true],
            ['scope' => 'subject', 'value' => 'customer'],
            ['scope' => 'document', 'value' => 'not-an-id', '--erase' => true],
            ['scope' => 'document', 'value' => self::docId(1)->value],
            ['scope' => 'tenant'],
            ['scope' => 'actor', 'value' => "bad\x01actor"],
        ] as $input) {
            self::assertSame(2, $this->command('nowo:document-extract:personal-data', $input)->getStatusCode(), (string) json_encode($input));
        }
        $tester = $this->command('nowo:document-extract:personal-data', ['scope' => 'document', 'value' => self::docId(1)->value, '--erase' => true]);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Not found.', $tester->getDisplay());
    }

    #[Test]
    public function consoleValuesAreTyped(): void
    {
        self::assertSame('5', ConsoleValue::string(5));
        self::assertSame('', ConsoleValue::string(['x']));
        self::assertSame(7, ConsoleValue::int('7'));
        self::assertSame(0, ConsoleValue::int('seven'));
    }

    private function store(): ExtractionStoreInterface
    {
        return $this->service(ExtractionStoreInterface::class, ExtractionStoreInterface::class);
    }

    private function payloadColumn(string $table, int $number): string
    {
        $payload = $this->connection()->fetchOne('SELECT payload FROM ' . $table . ' WHERE id = ?', [self::docId($number)->value]);
        self::assertIsString($payload);

        return $payload;
    }
}
