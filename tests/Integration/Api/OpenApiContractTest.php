<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Api;

use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Type\CardStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\DeliveryNoteType;
use Nowo\DocumentExtractKitBundle\Domain\Type\PurchaseOrderType;
use Nowo\DocumentExtractKitBundle\Domain\Type\TransferReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\UtilityBillType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Controller\ApiProblem;
use Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Routing\DocumentExtractRouteLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Yaml\Yaml;

use function array_keys;
use function array_map;
use function array_values;
use function dirname;
use function is_array;
use function sort;
use function strlen;
use function strtolower;
use function substr;

/**
 * `docs/openapi/v1.yaml` describes every route of the API loader and every problem code and intake reason the API
 * answers (and nothing more).
 */
#[CoversClass(DocumentExtractRouteLoader::class)]
final class OpenApiContractTest extends TestCase
{
    #[Test]
    public function everyRouteIsDescribed(): void
    {
        $spec   = self::spec();
        $paths  = self::map($spec['paths'] ?? null);
        $base   = '/api' . DocumentExtractRouteLoader::API_PATH;
        $routes = (new DocumentExtractRouteLoader(null, 'test', '/api'))->load('.', DocumentExtractRouteLoader::API_TYPE);
        self::assertSame($base, self::map(self::map($spec['servers'] ?? null)[0] ?? null)['url'] ?? null);

        $described = [];
        foreach ($paths as $path => $operations) {
            foreach (array_keys(self::map($operations)) as $method) {
                if ($method !== 'parameters') {
                    $described[] = $method . ' ' . $path;
                }
            }
        }
        $routed = [];
        foreach ($routes as $route) {
            foreach ($route->getMethods() as $method) {
                $routed[] = strtolower($method) . ' ' . substr($route->getPath(), strlen($base));
            }
        }
        sort($described);
        sort($routed);
        self::assertSame($routed, $described);
    }

    #[Test]
    public function everyProblemCodeReasonAndStatusIsListed(): void
    {
        $schemas = self::map(self::map(self::spec()['components'] ?? null)['schemas'] ?? null);
        $problem = self::map(self::map($schemas['Problem'] ?? null)['properties'] ?? null);

        self::assertEqualsCanonicalizing(array_keys(ApiProblem::DETAILS), self::map($problem['code'] ?? null)['enum'] ?? null);
        $reasons = array_values((new ReflectionClass(IntakeRefusedException::class))->getConstants());
        self::assertEqualsCanonicalizing($reasons, self::map($problem['reason'] ?? null)['enum'] ?? null);
        self::assertSame(array_map(static fn (ExtractionStatus $s): string => $s->value, ExtractionStatus::cases()), self::map($schemas['Status'] ?? null)['enum'] ?? null);
    }

    #[Test]
    public function theDataSchemasOfTheNewTypesAreTheirJsonSchemas(): void
    {
        $schemas = self::map(self::map(self::spec()['components'] ?? null)['schemas'] ?? null);
        foreach (['TransferReceiptData' => new TransferReceiptType(), 'CardStatementData' => new CardStatementType(), 'UtilityBillData' => new UtilityBillType(), 'PurchaseOrderData' => new PurchaseOrderType(), 'DeliveryNoteData' => new DeliveryNoteType()] as $name => $type) {
            self::assertEquals($type->jsonSchema(), $schemas[$name] ?? null, $name);
        }
        $document = self::map(self::map($schemas['Document'] ?? null)['required'] ?? null);
        self::assertContains('split_group', $document);
        self::assertContains('split_part', $document);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function spec(): array
    {
        return self::map(Yaml::parseFile(dirname(__DIR__, 3) . '/docs/openapi/v1.yaml'));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertTrue(is_array($value));

        return $value;
    }
}
