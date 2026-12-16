<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetRequest;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionBudgetGuardInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Psr\Clock\ClockInterface;

/**
 * The default budget guard: per tenant and UTC day, at most `remote_daily_calls` remote calls and
 * `remote_daily_pages` pages. The reservation is one conditional `UPDATE … WHERE calls + 1 <= cap`, so two workers can
 * never both take the last unit (no read-then-write).
 */
final readonly class DbalBudgetGuard implements ExtractionBudgetGuardInterface
{
    /**
     * Collaborators.
     */
    public function __construct(
        private Connection $connection,
        private TableNames $tables,
        private Settings $settings,
        private WriteRunnerInterface $writer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function reserve(BudgetRequest $request): bool
    {
        $calls = $this->settings->remoteDailyCalls();
        $pages = $this->settings->remoteDailyPages();
        if ($calls < 1 || $request->pages > $pages) {
            return false;
        }
        $day = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');

        return $this->writer->write(function () use ($request, $day, $calls, $pages): bool {
            DbalSql::insertIgnore($this->connection, $this->tables->usage(), ['tenant' => $request->tenant->value, 'usage_day' => $day, 'calls' => 0, 'pages' => 0], ['tenant', 'usage_day']);
            $changed = $this->connection->createQueryBuilder()->update($this->tables->usage())
                ->set('calls', 'calls + 1')
                ->set('pages', 'pages + :pages')
                ->where('tenant = :tenant')->andWhere('usage_day = :day')
                ->andWhere('calls + 1 <= :max_calls')->andWhere('pages + :pages <= :max_pages')
                ->setParameter('pages', $request->pages, ParameterType::INTEGER)
                ->setParameter('tenant', $request->tenant->value)
                ->setParameter('day', $day)
                ->setParameter('max_calls', $calls, ParameterType::INTEGER)
                ->setParameter('max_pages', $pages, ParameterType::INTEGER)
                ->executeStatement();

            return (int) $changed === 1;
        });
    }
}
