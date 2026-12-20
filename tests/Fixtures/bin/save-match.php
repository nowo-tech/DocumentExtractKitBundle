<?php

declare(strict_types=1);

/*
 * The second writer of the three-way match race test (ZNV-L3): opens its own connection to the test database, saves
 * the proposal of the given pair inside a transaction, prints "saved", holds the transaction open for the given
 * milliseconds, then commits and prints "committed".
 * Usage: php save-match.php <lower id> <higher id> <hold ms>
 */

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalThreeWayMatchStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestDatabase;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $low, $high, $hold] = $argv;

$connection = TestDatabase::connection();
$store      = new DbalThreeWayMatchStore($connection, new TableNames());
$connection->beginTransaction();
$store->save(ThreeWayMatch::pair(new TenantId('default'), new DocumentId($low), 'purchase_order', new DocumentId($high), 'invoice', [['code' => 'not_ordered', 'line' => 0, 'related_line' => null]], new DateTimeImmutable('2026-11-24 10:00:00')));
fwrite(\STDOUT, "saved\n");
fflush(\STDOUT);
usleep((int) $hold * 1000);
$connection->commit();
fwrite(\STDOUT, "committed\n");
fflush(\STDOUT);
